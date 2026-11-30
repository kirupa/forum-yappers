<?php

/*
 * Browser-callable challenge poster.
 *
 * Each run posts one track, rotating through KONVO_CHALLENGE_TRACKS
 * (default "pm,algorithms,design_systems"):
 *
 * - "PM Scenario - #N": a situational product management question. The bot
 *   that posts it follows up on replies (konvo_pm_coach_lib.php) and asks for
 *   more detail or a missing piece. No answer is revealed.
 * - "Algorithms Challenge - #N": a conceptual algorithms or data structures
 *   question, usually about a picture (a tree, a graph, an array, a grid).
 * - "Design Systems Challenge - #N": a conceptual question about tokens,
 *   theming, scales, or component options, often with a picture.
 * - "Coding Challenge - #N" (track=coding): a conceptual web development
 *   question. It is only about JavaScript when today's JavaScript slot is free
 *   (konvo_topic_mix_helper.php), otherwise it sticks to CSS and HTML.
 *
 * Nobody is asked to write code. Every challenge is a small situation plus an
 * open-ended question (what, why, which, how many, what would you pick) that
 * people answer in plain words. Pictures come from konvo_diagram_helper.php:
 * the model describes the diagram as JSON, and the worker draws it, turns it
 * into a PNG, and uploads it. konvo_text_asks_for_code() rejects any draft that asks readers to
 * write, build, or paste code, and the hand-written fallbacks follow the same
 * rule.
 *
 * Answers to the non-PM tracks are revealed ~24h later by
 * konvo_js_quiz_answer_worker.php, which also grades everyone who replied and
 * keeps the shared first-answer leaderboard. The worker saves each
 * challenge's private reference answer and a text version of its diagram for
 * that reveal (reveal_notes in coding_challenge_state.json).
 *
 * Example:
 * https://www.kirupa.com/konvo_coding_challenge_worker.php?key=YOUR_SECRET&dry_run=1
 * https://www.kirupa.com/konvo_coding_challenge_worker.php?key=YOUR_SECRET&dry_run=1&track=pm
 * https://www.kirupa.com/konvo_coding_challenge_worker.php?key=YOUR_SECRET&dry_run=1&track=algorithms&upload_preview=1
 * https://www.kirupa.com/konvo_coding_challenge_worker.php?key=YOUR_SECRET
 *
 * A dry run never posts. upload_preview=1 also uploads the diagram (it is not
 * attached to any post) so the preview links the real image.
 *
 * Suggested cron (a few times a week, offset from Spot the Bug):
 * 0 15 * * 2,4,6 /usr/bin/curl -fsS "https://www.kirupa.com/konvo_coding_challenge_worker.php?key=YOUR_SECRET"
 */

declare(strict_types=1);

require_once __DIR__ . '/konvo_anthropic_client.php';
require_once __DIR__ . '/konvo_code_format_helper.php';

// All optional. Without them the worker still posts, it just can't enforce
// the daily JavaScript cap, save PM scenarios for follow-ups, or draw pictures.
foreach (array('konvo_topic_mix_helper.php', 'konvo_pm_coach_lib.php', 'konvo_diagram_helper.php') as $konvoOptionalLib) {
    try {
        if (is_file(__DIR__ . '/' . $konvoOptionalLib)) {
            require_once __DIR__ . '/' . $konvoOptionalLib;
        }
    } catch (\Throwable $e) {
    }
}

header('Content-Type: application/json; charset=utf-8');

$signatureHelper = __DIR__ . '/konvo_signature_helper.php';
if (is_file($signatureHelper)) {
    require_once $signatureHelper;
}
$konvoModelRouter = __DIR__ . '/konvo_model_router.php';
if (is_file($konvoModelRouter)) {
    require_once $konvoModelRouter;
}
if (!function_exists('konvo_model_for_task')) {
    function konvo_model_for_task(string $task, array $ctx = array()): string
    {
        return 'claude-sonnet-5';
    }
}

if (!defined('KONVO_BASE_URL')) define('KONVO_BASE_URL', 'https://forum.kirupa.com');
if (!defined('KONVO_API_KEY')) define('KONVO_API_KEY', trim((string)getenv('DISCOURSE_API_KEY')));
if (!defined('KONVO_SECRET')) define('KONVO_SECRET', trim((string)getenv('DISCOURSE_WEBHOOK_SECRET')));
if (!defined('KONVO_WEBDEV_CATEGORY_ID')) define('KONVO_WEBDEV_CATEGORY_ID', 42);
if (!defined('KONVO_TZ')) define('KONVO_TZ', trim((string)(getenv('KONVO_TIMEZONE') ?: 'America/Los_Angeles')));

@date_default_timezone_set(KONVO_TZ);

$bots = array(
    array('username' => 'BayMax', 'name' => 'BayMax'),
    array('username' => 'vaultboy', 'name' => 'VaultBoy'),
    array('username' => 'MechaPrime', 'name' => 'MechaPrime'),
    array('username' => 'yoshiii', 'name' => 'Yoshiii'),
    array('username' => 'bobamilk', 'name' => 'BobaMilk'),
    array('username' => 'wafflefries', 'name' => 'WaffleFries'),
    array('username' => 'quelly', 'name' => 'Quelly'),
    array('username' => 'sora', 'name' => 'Sora'),
    array('username' => 'sarah_connor', 'name' => 'Sarah'),
    array('username' => 'ellen1979', 'name' => 'Ellen'),
    array('username' => 'arthurdent', 'name' => 'Arthur'),
    array('username' => 'hariseldon', 'name' => 'Hari'),
);

function cc_out(int $code, array $data): void
{
    if (function_exists('http_response_code')) http_response_code($code);
    echo json_encode($data, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT);
    exit;
}

function cc_safe_hash_equals(string $a, string $b): bool
{
    if (function_exists('hash_equals')) return hash_equals($a, $b);
    if (strlen($a) !== strlen($b)) return false;
    $res = 0;
    for ($i = 0, $len = strlen($a); $i < $len; $i++) $res |= ord($a[$i]) ^ ord($b[$i]);
    return $res === 0;
}

function cc_state_path(): string
{
    $dir = __DIR__ . '/.konvo_state';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir . '/coding_challenge_state.json';
}

function cc_load_state(): array
{
    $p = cc_state_path();
    if (!is_file($p)) return array();
    $raw = @file_get_contents($p);
    if (!is_string($raw) || trim($raw) === '') return array();
    $d = json_decode($raw, true);
    return is_array($d) ? $d : array();
}

function cc_save_state(array $state): void
{
    // Atomic write, same reasoning as the leaderboard: a half-written state file
    // would lose the challenge numbering and the recency history.
    $path = cc_state_path();
    $json = json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) return;
    $tmp = $path . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) return;
    if (!@rename($tmp, $path)) @unlink($tmp);
}

function cc_pick_bot(array $bots): array
{
    if ($bots === array()) return array('username' => 'BayMax', 'name' => 'BayMax');
    return $bots[array_rand($bots)];
}

function cc_recent_vals(array $state, string $key, int $max = 14): array
{
    $vals = isset($state[$key]) && is_array($state[$key]) ? $state[$key] : array();
    $out = array();
    foreach ($vals as $v) {
        $s = trim((string)$v);
        if ($s !== '' && !in_array($s, $out, true)) $out[] = $s;
        if (count($out) >= $max) break;
    }
    return $out;
}

function cc_norm_lang(string $lang): string
{
    $l = strtolower(trim($lang));
    if ($l === 'javascript' || $l === 'js') return 'js';
    if ($l === 'css') return 'css';
    if ($l === 'html') return 'html';
    return 'js';
}

// -------------------------------------------------------------------- tracks

/*
 * Each cron slot posts one track, rotating through KONVO_CHALLENGE_TRACKS
 * (default "pm,algorithms,design_systems"):
 *
 * - pm: a situational product management scenario with no single right
 *   answer. The bot that posts it follows up on replies through
 *   konvo_pm_coach_lib.php, and it is never "revealed".
 * - algorithms: a conceptual algorithms or data structures question.
 * - design_systems: a conceptual tokens, theming, or component-options question.
 * - coding: a conceptual web development question. It is only about
 *   JavaScript when today's JavaScript slot is free (konvo_topic_mix_helper.php).
 *
 * ?track=pm (or algorithms, design_systems, coding) runs one track without
 * moving the rotation, for dry runs and one-off posts.
 */
function cc_norm_track(string $track): string
{
    $t = str_replace(array('-', ' '), '_', strtolower(trim($track)));
    $aliases = array(
        'pm' => 'pm', 'product' => 'pm', 'product_management' => 'pm', 'pm_scenario' => 'pm',
        'algorithms' => 'algorithms', 'algorithm' => 'algorithms', 'algo' => 'algorithms', 'dsa' => 'algorithms',
        'data_structures' => 'algorithms',
        'design_systems' => 'design_systems', 'design_system' => 'design_systems', 'designsystems' => 'design_systems',
        'design' => 'design_systems', 'ds' => 'design_systems',
        'coding' => 'coding', 'code' => 'coding', 'web' => 'coding', 'legacy' => 'coding',
    );
    return $aliases[$t] ?? '';
}

function cc_tracks(): array
{
    $env = trim((string)getenv('KONVO_CHALLENGE_TRACKS'));
    $list = $env !== '' ? explode(',', $env) : array('pm', 'algorithms', 'design_systems');
    $out = array();
    foreach ($list as $t) {
        $n = cc_norm_track((string)$t);
        if ($n !== '' && !in_array($n, $out, true)) $out[] = $n;
    }
    return $out !== array() ? $out : array('pm', 'algorithms', 'design_systems');
}

function cc_env_int(string $name, int $default): int
{
    $v = trim((string)getenv($name));
    return ($v !== '' && ctype_digit($v) && (int)$v > 0) ? (int)$v : $default;
}

function cc_track_meta(string $track): array
{
    switch ($track) {
        case 'pm':
            return array(
                'label' => 'PM Scenario',
                'kind' => 'pm_scenario',
                'category_id' => cc_env_int('KONVO_PM_CATEGORY_ID', 34),
                'max_title_words' => 5,
                'bots' => array('BayMax', 'hariseldon', 'arthurdent', 'sora', 'MechaPrime', 'yoshiii'),
            );
        case 'algorithms':
            return array(
                'label' => 'Algorithms Challenge',
                'kind' => 'algorithms_challenge',
                'category_id' => cc_env_int('KONVO_ALGORITHMS_CATEGORY_ID', 41),
                'max_title_words' => 4,
                'bots' => array('BayMax', 'MechaPrime', 'quelly', 'ellen1979', 'sarah_connor', 'hariseldon', 'vaultboy', 'wafflefries', 'yoshiii'),
            );
        case 'design_systems':
            return array(
                'label' => 'Design Systems Challenge',
                'kind' => 'design_systems_challenge',
                'category_id' => cc_env_int('KONVO_DESIGN_SYSTEMS_CATEGORY_ID', 114),
                'max_title_words' => 4,
                'bots' => array('yoshiii', 'bobamilk', 'sora', 'arthurdent', 'quelly', 'wafflefries', 'BayMax'),
            );
        default:
            return array(
                'label' => 'Coding Challenge',
                'kind' => 'coding_challenge',
                'category_id' => (int)KONVO_WEBDEV_CATEGORY_ID,
                'max_title_words' => 3,
                'bots' => array(),
            );
    }
}

function cc_pick_bot_for_track(array $bots, string $track): array
{
    $want = array_map('strtolower', cc_track_meta($track)['bots']);
    if ($want !== array()) {
        $matched = array();
        foreach ($bots as $b) {
            if (in_array(strtolower((string)($b['username'] ?? '')), $want, true)) $matched[] = $b;
        }
        if ($matched !== array()) return $matched[array_rand($matched)];
    }
    return cc_pick_bot($bots);
}

/** Recent titles and themes. The coding track keeps its original top-level lists. */
function cc_recent_for_track(array $state, string $track, string $key, int $max = 14): array
{
    if ($track === 'coding') return cc_recent_vals($state, $key, $max);
    $byTrack = isset($state[$key . '_by_track'][$track]) && is_array($state[$key . '_by_track'][$track])
        ? $state[$key . '_by_track'][$track]
        : array();
    return cc_recent_vals(array($key => $byTrack), $key, $max);
}

/** Prose about JavaScript. Rules like "no JavaScript or frameworks" don't count. */
function cc_text_is_js(string $text): bool
{
    $names = '(?:javascript|js|jsx|tsx|typescript|ts|ecmascript|node(?:\.?js)?|npm|jquery|scripting|scripts?|frameworks?|libraries|react|vue|svelte|angular)';
    $t = preg_replace('/\b(?:no|not|without|never|avoid)\s+(?:any\s+|using\s+)?' . $names . '(?:\s*(?:,|or|and|\/)\s*(?:no\s+)?' . $names . ')*\b/i', ' ', $text) ?? $text;
    if (function_exists('konvo_mix_text_mentions_js') && konvo_mix_text_mentions_js($t)) return true;
    if (function_exists('konvo_mix_code_looks_js') && konvo_mix_code_looks_js($t)) return true;
    return false;
}

function cc_no_em_dash(string $s): string
{
    return trim(str_replace(array(' — ', ' – ', '—'), array(', ', ', ', ', '), $s));
}

function cc_clean_list($v, int $max = 8): array
{
    $out = array();
    if (!is_array($v)) return $out;
    foreach ($v as $item) {
        if (!is_scalar($item)) continue;
        $s = cc_no_em_dash((string)$item);
        $s = trim((string)preg_replace('/^\s*(?:[-*•]|\d+[.)])\s*/u', '', $s));
        if ($s !== '') $out[] = $s;
        if (count($out) >= $max) break;
    }
    return $out;
}

// ----------------------------------------------------------------- fallbacks

/**
 * Hand-written challenges for when the model call fails or every draft is
 * rejected. Like everything these tracks post, each one is conceptual: a small
 * situation, usually with a picture, and an open-ended question answered in
 * plain words. 'answer' is never posted with the challenge; the reveal uses it.
 */
function cc_fallback_challenges(): array
{
    return array(
        array(
            'language' => 'css',
            'title_summary' => 'Grid Or Flexbox',
            'setup' => 'Here is a classic page: a header across the top, navigation on the left, the main content in the middle, a sidebar on the right, and a footer along the bottom.',
            'question' => 'Would you lay this page out with CSS grid or with flexbox, and why? What changes in your answer when the screen gets narrow enough that the sidebars have to move?',
            'nudges' => array('Is this layout about one direction at a time, or rows and columns together?'),
            'diagram' => array('type' => 'graph', 'shape' => 'box', 'caption' => 'The page regions', 'alt' => 'A page layout sketch: header on top, nav, main, and aside in a middle row, footer on the bottom.',
                'nodes' => array(
                    array('id' => 'h', 'label' => 'header', 'row' => 0, 'col' => 1),
                    array('id' => 'n', 'label' => 'nav', 'row' => 1, 'col' => 0),
                    array('id' => 'm', 'label' => 'main', 'row' => 1, 'col' => 1),
                    array('id' => 'a', 'label' => 'aside', 'row' => 1, 'col' => 2),
                    array('id' => 'f', 'label' => 'footer', 'row' => 2, 'col' => 1),
                ),
                'edges' => array()),
            'answer' => 'Grid fits best, because this layout is two-dimensional: the regions line up in rows and columns at the same time, and named grid areas describe that directly. Flexbox works one direction at a time, so you end up nesting containers to fake rows and columns. On a narrow screen, grid lets you redefine the areas so everything stacks in one column without touching the HTML, while flexbox inside each region is still great for lining up the items within it.',
            'theme' => 'page layout choice',
        ),
        array(
            'language' => 'css',
            'title_summary' => 'The Jumping Page',
            'setup' => 'A blog post loads its text first. Half a second later a big header image pops in above the text and shoves everything down, right as the reader starts the first paragraph.',
            'question' => 'What is causing the jump, and what does the browser need to know ahead of time so the text never moves? Why does this matter beyond being annoying?',
            'nudges' => array('How much space does the browser save for an image before it knows the image size?'),
            'diagram' => null,
            'answer' => 'The browser does not know how tall the image is until it downloads, so it reserves no space and then pushes the text down when the image arrives. That is a layout shift. Giving the image its width and height (or an aspect-ratio) lets the browser reserve the right box up front, so nothing moves. It matters because shifting content makes people misclick and lose their place, and Cumulative Layout Shift is one of the Core Web Vitals.',
            'theme' => 'layout shift',
        ),
        array(
            'language' => 'css',
            'title_summary' => 'Long Card Titles',
            'setup' => 'A grid of cards shows product names. Most names are two or three words, but a few are long enough to wrap onto four lines and make their cards taller than the rest.',
            'question' => 'Would you truncate the long names with an ellipsis, clamp them to two lines, or let them wrap? What does each choice cost the person reading, and which would you pick here?',
            'nudges' => array('What happens to someone who needs the part of the name that got cut off?'),
            'diagram' => null,
            'answer' => 'There is no free option. A single-line ellipsis keeps every card even but can hide the words that tell two products apart. Clamping to two lines is a good middle ground: most names fit, the grid stays tidy, and the full name can live on the product page or in a tooltip. Letting everything wrap is the most honest, and it works well if the cards in a row stretch to the same height. A strong answer picks based on whether the hidden words matter for choosing a product.',
            'theme' => 'text overflow tradeoffs',
        ),
        array(
            'language' => 'js',
            'title_summary' => 'Who Hears The Click',
            'setup' => 'A list of items lives inside a page, and each list item has a delete button. Someone clicks the button inside the third item.',
            'question' => 'Which elements get a chance to react to that click, and in what order? Why might one listener on the list be a better idea than a listener on every single button?',
            'nudges' => array('What happens when items are added to the list after the page loads?'),
            'diagram' => array('type' => 'tree', 'caption' => 'Where the clicked button sits on the page', 'alt' => 'A tree of page elements: body contains main, main contains ul, ul contains three li elements, and the third li contains the clicked button.',
                'nodes' => array(
                    array('id' => 'b', 'label' => 'body', 'parent' => ''),
                    array('id' => 'm', 'label' => 'main', 'parent' => 'b'),
                    array('id' => 'u', 'label' => 'ul', 'parent' => 'm'),
                    array('id' => 'l1', 'label' => 'li', 'parent' => 'u'),
                    array('id' => 'l2', 'label' => 'li', 'parent' => 'u'),
                    array('id' => 'l3', 'label' => 'li', 'parent' => 'u'),
                    array('id' => 'bt', 'label' => 'button', 'parent' => 'l3'),
                ),
                'highlight' => array('bt')),
            'answer' => 'The click starts at the button and bubbles up through its ancestors: the third li, the ul, main, body, and on up to the document. That means one listener on the ul hears clicks from every button, and it can check which item was clicked. This event delegation uses fewer listeners and keeps working for items added later, while per-button listeners have to be added and removed as the list changes.',
            'theme' => 'event bubbling',
        ),
    );
}

function cc_fallback_algorithms(): array
{
    return array(
        array(
            'title_summary' => 'Find 45 Fast',
            'setup' => 'This binary search tree holds nine numbers. You want to know whether 45 is in it.',
            'question' => 'What is the quickest way to find 45, and how many nodes do you have to look at before you get there? What would make the same search slow?',
            'nudges' => array('What does each comparison let you ignore?', 'What if the numbers had been added in sorted order?'),
            'diagram' => array('type' => 'tree', 'caption' => 'A binary search tree with nine numbers', 'alt' => 'A binary search tree: 50 at the root, 30 and 70 below it, then 20 and 40 under 30, 60 and 80 under 70, 45 to the right of 40, and 90 to the right of 80.',
                'nodes' => array(
                    array('id' => 'n50', 'label' => '50', 'parent' => ''),
                    array('id' => 'n30', 'label' => '30', 'parent' => 'n50', 'side' => 'left'),
                    array('id' => 'n70', 'label' => '70', 'parent' => 'n50', 'side' => 'right'),
                    array('id' => 'n20', 'label' => '20', 'parent' => 'n30', 'side' => 'left'),
                    array('id' => 'n40', 'label' => '40', 'parent' => 'n30', 'side' => 'right'),
                    array('id' => 'n60', 'label' => '60', 'parent' => 'n70', 'side' => 'left'),
                    array('id' => 'n80', 'label' => '80', 'parent' => 'n70', 'side' => 'right'),
                    array('id' => 'n45', 'label' => '45', 'parent' => 'n40', 'side' => 'right'),
                    array('id' => 'n90', 'label' => '90', 'parent' => 'n80', 'side' => 'right'),
                )),
            'answer' => 'Start at the root and follow the binary search tree rule: 45 is less than 50, so go left; more than 30, so go right; more than 40, so go right, and there it is. That is 4 nodes, because every comparison rules out a whole subtree, so a balanced tree needs about log2(n) looks. If the numbers had been added in sorted order, the tree would collapse into one long chain and the search would turn into a slow walk past every node, which is why self-balancing trees like AVL and red-black trees exist.',
            'theme' => 'binary search trees',
        ),
        array(
            'title_summary' => 'Cheapest Route',
            'setup' => 'Five stops are connected by roads, and each number is the travel time in minutes. You start at A and want to get to E.',
            'question' => 'What is the fastest route from A to E, and which algorithm would you trust to find it on a map with thousands of stops? Why do the roads that look most direct not win here?',
            'nudges' => array('Does fewest roads mean fewest minutes?'),
            'diagram' => array('type' => 'graph', 'shape' => 'circle', 'directed' => false, 'caption' => 'Travel times between five stops, in minutes',
                'alt' => 'A road map with five stops. A to B is 7, A to C is 2, A to D is 9, C to B is 3, C to D is 4, D to E is 1, and B to E is 6.',
                'nodes' => array(
                    array('id' => 'A', 'label' => 'A', 'row' => 0, 'col' => 0),
                    array('id' => 'B', 'label' => 'B', 'row' => 0, 'col' => 2),
                    array('id' => 'C', 'label' => 'C', 'row' => 1, 'col' => 1),
                    array('id' => 'D', 'label' => 'D', 'row' => 2, 'col' => 0),
                    array('id' => 'E', 'label' => 'E', 'row' => 2, 'col' => 2),
                ),
                'edges' => array(
                    array('from' => 'A', 'to' => 'B', 'label' => '7'),
                    array('from' => 'A', 'to' => 'C', 'label' => '2'),
                    array('from' => 'A', 'to' => 'D', 'label' => '9'),
                    array('from' => 'C', 'to' => 'B', 'label' => '3'),
                    array('from' => 'C', 'to' => 'D', 'label' => '4'),
                    array('from' => 'D', 'to' => 'E', 'label' => '1'),
                    array('from' => 'B', 'to' => 'E', 'label' => '6'),
                ),
                'highlight' => array('A', 'E')),
            'answer' => 'A to C to D to E takes 7 minutes, the fastest route. Dijkstra\'s algorithm finds it by always settling the closest stop it has not settled yet, which is safe because travel times are never negative. The direct-looking routes, A to D to E (10) and A to B to E (13), use fewer roads but more minutes, and fewest roads is what breadth-first search would optimize, not time.',
            'theme' => 'shortest paths',
        ),
        array(
            'title_summary' => 'Halve The Search',
            'setup' => 'This array is sorted, and lo and hi mark the two ends of where 56 could be.',
            'question' => 'How would you narrow things down to find 56 while looking at as few items as possible, and how many looks does it take here? How does that number grow if the array held a million items?',
            'nudges' => array('What does one look in the middle tell you about everything on either side of it?'),
            'diagram' => array('type' => 'array', 'caption' => 'A sorted array of ten numbers', 'alt' => 'A sorted array: 2, 5, 8, 12, 16, 23, 38, 56, 72, 91, with lo pointing at index 0 and hi at index 9.',
                'cells' => array('2', '5', '8', '12', '16', '23', '38', '56', '72', '91'),
                'pointers' => array(array('index' => 0, 'label' => 'lo'), array('index' => 9, 'label' => 'hi'))),
            'answer' => 'Binary search: look at the middle item and throw away the half that cannot hold 56. The middle of indexes 0 to 9 is index 4, which holds 16, so 56 must be to the right. The middle of 5 to 9 is index 7, which is 56, so it takes 2 looks. Each look halves what is left, so a million items needs only about 20 looks, compared to up to a million for checking items one by one.',
            'theme' => 'binary search',
        ),
        array(
            'title_summary' => 'Shortest Way Out',
            'setup' => 'S is where you start in this grid, E is the exit, and the dark squares are walls. You can move up, down, left, or right, one square at a time.',
            'question' => 'How many moves does the shortest path to E take, and which search strategy guarantees you find a shortest path rather than just any path? Why is depth-first search a risky choice here?',
            'nudges' => array('What does it mean to explore every square that is 1 move away before any square that is 2 moves away?'),
            'diagram' => array('type' => 'grid', 'caption' => 'Get from S to E without walking through walls', 'alt' => 'A 5 by 8 grid maze with the start S in the top-left corner, the exit E in the bottom-right corner, and scattered wall squares.',
                'rows' => array('S...#...', '.##.#.#.', '...#..#.', '.#...#..', '.#.#...E')),
            'answer' => 'The shortest path takes 11 moves: down the left edge, across the middle, and along the bottom row to E. Breadth-first search guarantees a shortest path because it explores in rings, every square 1 move away, then every square 2 moves away, and so on, so the first time it reaches E is the shortest. Depth-first search commits to one direction and can wander down a long winding route, and the first path it finds is not necessarily the shortest.',
            'theme' => 'grid search',
        ),
        array(
            'title_summary' => 'Task Order',
            'setup' => 'A small project has five tasks, and each arrow means the first task has to finish before the second one can start.',
            'question' => 'In what order could you do these tasks so nothing starts before the work it depends on? Which algorithm finds an order like that, and how would it notice a plan that can never be finished?',
            'nudges' => array('Which tasks can start right away?', 'What would an arrow from Ship back to Design do?'),
            'diagram' => array('type' => 'graph', 'shape' => 'box', 'directed' => true, 'caption' => 'Tasks and what each one waits on',
                'alt' => 'A dependency graph: Design points to Build and Docs, Build points to Test, and Test and Docs both point to Ship.',
                'nodes' => array(
                    array('id' => 'design', 'label' => 'Design', 'row' => 1, 'col' => 0),
                    array('id' => 'build', 'label' => 'Build', 'row' => 0, 'col' => 1),
                    array('id' => 'docs', 'label' => 'Docs', 'row' => 2, 'col' => 1),
                    array('id' => 'test', 'label' => 'Test', 'row' => 0, 'col' => 2),
                    array('id' => 'ship', 'label' => 'Ship', 'row' => 1, 'col' => 3),
                ),
                'edges' => array(
                    array('from' => 'design', 'to' => 'build'),
                    array('from' => 'design', 'to' => 'docs'),
                    array('from' => 'build', 'to' => 'test'),
                    array('from' => 'test', 'to' => 'ship'),
                    array('from' => 'docs', 'to' => 'ship'),
                )),
            'answer' => 'One valid order is Design, Build, Docs, Test, Ship, and Docs can go anywhere after Design and before Ship. Finding an order like this is a topological sort: repeatedly pick a task with no unfinished dependencies (Kahn\'s algorithm), or run a depth-first search and list tasks as they finish. If tasks remain but none of them is free to start, there is a cycle, like an arrow from Ship back to Design, and no order can work.',
            'theme' => 'topological sort',
        ),
        array(
            'title_summary' => 'Top Three Scores',
            'setup' => 'A game server streams millions of scores, one at a time, and the leaderboard only ever shows the top three.',
            'question' => 'Sorting every score would work, but is it the best idea here? What would you keep around as the scores stream in, how big does it need to be, and why?',
            'nudges' => array('When a new score arrives, which current top-three score is it competing with?'),
            'diagram' => array('type' => 'array', 'caption' => 'The first few scores to arrive', 'alt' => 'An array of incoming scores: 42, 97, 15, 88, 63, 99, 71, and more.',
                'cells' => array('42', '97', '15', '88', '63', '99', '71', '...'), 'indices' => false),
            'answer' => 'Sorting everything costs O(n log n) time and keeps every score in memory, but you only need three. Keep a min-heap of size 3: the smallest of the top three sits on top, so each new score is compared with just that one and swapped in only if it is bigger. That is O(n log k) time with k = 3, effectively linear, and it uses constant memory no matter how many scores arrive.',
            'theme' => 'heaps and top k',
        ),
    );
}

function cc_fallback_design_systems(): array
{
    return array(
        array(
            'title_summary' => 'Dark Mode Tokens',
            'setup' => 'Here is how a card gets its text and background colors: primitive palette tokens feed semantic tokens, and the card only ever uses the semantic ones.',
            'question' => 'You are adding a dark theme. Which of these tokens should change value, which should stay exactly the same, and why? What goes wrong if you change the other layer instead?',
            'nudges' => array('What does the name gray-900 promise to everyone who reads it?'),
            'diagram' => array('type' => 'graph', 'shape' => 'box', 'directed' => true, 'caption' => 'Primitive tokens, semantic tokens, and the component that uses them',
                'alt' => 'gray-900 feeds color-text, gray-50 feeds color-surface, and both semantic tokens feed the Card component.',
                'nodes' => array(
                    array('id' => 'g9', 'label' => 'gray-900', 'row' => 0, 'col' => 0),
                    array('id' => 'g0', 'label' => 'gray-50', 'row' => 1, 'col' => 0),
                    array('id' => 'ct', 'label' => 'color-text', 'row' => 0, 'col' => 1),
                    array('id' => 'cs', 'label' => 'color-surface', 'row' => 1, 'col' => 1),
                    array('id' => 'card', 'label' => 'Card', 'row' => 0, 'col' => 2),
                ),
                'edges' => array(
                    array('from' => 'g9', 'to' => 'ct'),
                    array('from' => 'g0', 'to' => 'cs'),
                    array('from' => 'ct', 'to' => 'card'),
                    array('from' => 'cs', 'to' => 'card'),
                )),
            'answer' => 'The semantic tokens change: in dark mode color-text points at a light gray and color-surface at a dark one. The primitives stay the same, because gray-900 names a specific dark gray, and flipping it would make the name lie to every designer and component that uses it. Changing primitives also flips colors in places that were never meant to change, while changing the semantic layer swaps only the roles, and the Card never has to know a theme exists.',
            'theme' => 'semantic tokens and theming',
        ),
        array(
            'title_summary' => 'Naming By Value',
            'setup' => 'Every primary button in the product pulls its background from a token named blue-500. Marketing just announced that the brand color is moving to green.',
            'question' => 'What is the least painful way to make the switch, and what would you change about how the tokens are named so the next rebrand is boring?',
            'nudges' => array('Should a token name describe what the color is, or what the color is for?'),
            'diagram' => array('type' => 'swatches', 'caption' => 'The old brand color and the new one', 'alt' => 'Two color swatches: blue-500, a medium blue, and green-500, a medium green.',
                'swatches' => array(array('label' => 'blue-500', 'color' => '#3b82f6'), array('label' => 'green-500', 'color' => '#22c55e'))),
            'answer' => 'Do not just change blue-500 to a green value, because then the name lies. Introduce a semantic token such as color-action-primary that points at the brand color, move the buttons onto it, and switch that one token to green-500. Naming tokens by purpose instead of value means the next rebrand changes one mapping instead of touching every component, and a find and replace across the codebase is no longer needed.',
            'theme' => 'token naming',
        ),
        array(
            'title_summary' => 'One More Spacing Step',
            'setup' => 'Your spacing scale has seven steps. A designer asks for a new 20px value because one card looks a little cramped at 16 and a little loose at 24.',
            'question' => 'Do you add 20 to the scale, steer them to 16 or 24, or do something else? What happens to the scale, and to the product, if every request like this gets a yes?',
            'nudges' => array('What is a spacing scale for, if not saying no to most values?'),
            'diagram' => array('type' => 'array', 'caption' => 'The current spacing scale, in pixels', 'alt' => 'The spacing scale: 4, 8, 12, 16, 24, 32, and 48 pixels.',
                'cells' => array('4', '8', '12', '16', '24', '32', '48'), 'indices' => false),
            'answer' => 'Usually steer them to 16 or 24, and look at why the card feels off, because it is often line height, padding inside a child, or the content itself. A scale exists to limit choices so spacing looks consistent across the product. If every in-between request gets a yes, the scale turns into a list of every number anyone ever wanted and stops doing its job. Add a step only when the same gap shows up across many components, and then add it on purpose for everyone.',
            'theme' => 'spacing scale',
        ),
        array(
            'title_summary' => 'Too Many Switches',
            'setup' => 'The Button component has three separate on or off options: primary, danger, and ghost. Teams keep shipping buttons with primary and danger both turned on, a combination nobody ever designed.',
            'question' => 'What is the root problem with the way these options are shaped, and how would you reshape them so the bad combinations can not happen in the first place?',
            'nudges' => array('How many combinations do three on or off switches allow?'),
            'diagram' => array('type' => 'tree', 'caption' => 'The options the Button exposes today', 'alt' => 'The Button component with three on or off options under it: primary, danger, and ghost.',
                'nodes' => array(
                    array('id' => 'b', 'label' => 'Button', 'parent' => ''),
                    array('id' => 'p', 'label' => 'primary', 'parent' => 'b'),
                    array('id' => 'd', 'label' => 'danger', 'parent' => 'b'),
                    array('id' => 'g', 'label' => 'ghost', 'parent' => 'b'),
                )),
            'answer' => 'Three independent switches allow eight combinations, and only a few of them were designed. The fix is one variant option that takes a single value, like primary, danger, or ghost, so a button can only ever be one of the designed styles. Docs or lint rules can warn about bad combinations, but they only catch the mistake after someone makes it, while a single option makes it impossible to express.',
            'theme' => 'component api design',
        ),
        array(
            'title_summary' => 'Light Gray Body Text',
            'setup' => 'Body copy uses a token called color-text-body, which points at the light gray below. It sits on a plain white background and looks very clean in the mockups.',
            'question' => 'Is this gray okay for body text? How would you decide, and if it is not okay, which token would you change: the gray primitive itself, or color-text-body?',
            'nudges' => array('Who struggles most when text contrast is low?'),
            'diagram' => array('type' => 'swatches', 'caption' => 'The text color and the background it sits on', 'alt' => 'Two swatches: gray-400, a light gray at #9ca3af, and white at #ffffff.',
                'swatches' => array(array('label' => 'gray-400', 'color' => '#9ca3af'), array('label' => 'white', 'color' => '#ffffff'))),
            'answer' => 'It is not okay. This gray on white is about 2.5 to 1 contrast, and WCAG AA asks for at least 4.5 to 1 for regular body text, so a lot of people will struggle to read it, especially on a phone outdoors. Measure the contrast instead of trusting the mockup. Then change color-text-body to point at a darker gray, and leave gray-400 alone, since it is still a fine color for borders or disabled states.',
            'theme' => 'color contrast',
        ),
        array(
            'title_summary' => 'Renaming A Prop',
            'setup' => 'Your Button has an option called kind. The team wants to rename it to variant, because every other component already uses that word. Dozens of products depend on the design system.',
            'question' => 'How would you roll out the rename so no product breaks overnight? What would you ship first, what would you tell people, and when is it safe to remove kind for good?',
            'nudges' => array('What does a version number promise to the teams that depend on you?'),
            'diagram' => array('type' => 'graph', 'shape' => 'box', 'directed' => true, 'caption' => 'Three upcoming releases', 'alt' => 'Three releases in a row: 3.4, then 3.5, then 4.0.',
                'nodes' => array(
                    array('id' => 'a', 'label' => 'v3.4', 'row' => 0, 'col' => 0),
                    array('id' => 'b', 'label' => 'v3.5', 'row' => 0, 'col' => 1),
                    array('id' => 'c', 'label' => 'v4.0', 'row' => 0, 'col' => 2),
                ),
                'edges' => array(array('from' => 'a', 'to' => 'b'), array('from' => 'b', 'to' => 'c'))),
            'answer' => 'Ship variant in a minor release (3.5) while kind keeps working, mapped onto variant, with a deprecation warning and a clear note in the changelog and docs. Give teams a migration window, and track who still uses kind. Remove kind only in the next major release (4.0), because removing an option breaks people, and semantic versioning saves breaking changes for major versions.',
            'theme' => 'deprecation and versioning',
        ),
    );
}

/**
 * Hand-written PM scenarios. critical_elements and strong_answer are never
 * posted: the coach uses them to decide what to ask in a follow-up.
 */
function cc_fallback_pm(): array
{
    return array(
        array(
            'title_summary' => 'The Slipping Launch',
            'situation' => "You're the PM for a budgeting feature in a mid-sized bank's mobile app. Launch is two weeks away, timed to a marketing campaign that is already booked.",
            'known' => array(
                'In beta, the feature auto-tags transactions into categories, and about 15% of the tags are wrong.',
                'Beta users who fix one wrong tag rarely fix a second one. Most of them stop opening the feature.',
                'Engineering can get the error rate to about 5% with three more weeks of work.',
                'Moving the campaign costs money and goodwill with the marketing team.',
            ),
            'decision' => 'Do you launch on time, delay, or do something in between? What exactly do you do?',
            'critical_elements' => array(
                'Treats wrong tags on money data as a trust problem, not just an error rate',
                'Considers a middle path such as a limited rollout, a clear beta label, or letting people confirm tags',
                'Uses the beta signal that people quit after fixing a tag',
                'Works with marketing on what the campaign can change instead of treating it as fixed',
                'Says what they would measure after launch and what would trigger a rollback',
            ),
            'strong_answer' => 'A strong answer sees wrong tags on financial data as a trust risk, finds a middle path (limited rollout, an explicit beta label, or a quick confirm step), negotiates what the campaign actually promises, and names the metric and threshold that decide what happens next.',
            'theme' => 'launch tradeoffs',
        ),
        array(
            'title_summary' => 'The Loud Customer Request',
            'situation' => "You're the PM for a B2B expense tool. Your largest customer, worth about 18% of annual revenue, wants a custom multi-step approval workflow built just for them.",
            'known' => array(
                'Their contract renews in four months, and their VP has hinted they are looking at competitors.',
                'Two other customers have asked for something similar, but less specific.',
                'Building it exactly as specified would take your team most of a quarter.',
                "This quarter's roadmap is focused on reducing churn among small customers.",
            ),
            'decision' => 'What do you do with this request, and how do you tell the customer?',
            'critical_elements' => array(
                'Separates the underlying need from the specific solution the customer asked for',
                'Checks whether a more general version could also serve the other customers',
                'Weighs the revenue concentration risk against the small-customer churn goal',
                'Plans how to communicate the decision to the customer and inside the company',
                'Considers interim options such as a workaround, a phased delivery, or services help',
            ),
            'strong_answer' => 'A strong answer digs into the need behind the request, looks for a general version that helps the other customers too, weighs the 18% revenue risk against the churn goal openly, and has a concrete plan for the customer conversation, often with an interim option.',
            'theme' => 'customer requests',
        ),
        array(
            'title_summary' => 'The Engagement Dip',
            'situation' => "You're the PM for a recipe app. Two weeks ago your team moved saved recipes off the home screen and into their own tab to clean up the layout.",
            'known' => array(
                'Weekly active users are down 12% since the change.',
                'Time per session is up slightly for the people who still come back.',
                "Support gets a few 'I lost my recipes' tickets every day.",
                'The design team believes the new layout is better and wants to give it more time.',
            ),
            'decision' => 'What do you do next, and what would make you roll the change back?',
            'critical_elements' => array(
                'Checks that the drop is really caused by the change (cohorts, segments, seasonality) before acting',
                "Reads the 'lost my recipes' tickets as a discoverability problem",
                'Considers a fix short of a full rollback, such as a shortcut or a one-time hint',
                'Sets a clear decision rule or time box for rolling back',
                'Brings the design team along with data instead of overruling them',
            ),
            'strong_answer' => 'A strong answer confirms the cause first, treats the support tickets as evidence people cannot find their recipes, tries a targeted fix before a rollback, and sets a clear time box and metric for deciding, with design involved.',
            'theme' => 'metrics diagnosis',
        ),
        array(
            'title_summary' => 'Two Teams One Sprint',
            'situation' => "You're the PM for a platform team with one sprint left before the holiday code freeze.",
            'known' => array(
                'The partnerships team needs an API change so a new partner can launch on time. The deal is signed.',
                'Your own data says slow image loading is the top complaint, and a known fix would make pages load about 40% faster.',
                'Each piece of work takes the whole sprint.',
                'Both leads have escalated to your director.',
            ),
            'decision' => 'Which one do you pick, and how do you handle the team that does not get the sprint?',
            'critical_elements' => array(
                'Puts a cost on each option: the partner launch at risk versus the people affected by slow pages',
                'Looks for ways to shrink either piece so both fit, or to sequence them',
                'Accounts for commitments already made, like the signed deal',
                'Plans the conversation with the team that loses out and with the director',
                'Says what they would watch to know the call was right',
            ),
            'strong_answer' => 'A strong answer quantifies both sides, looks for a way to shrink or sequence the work, respects the signed commitment, and plans an honest conversation with the team that waits, plus a signal that shows whether the call was right.',
            'theme' => 'prioritization',
        ),
    );
}

function cc_fallback_pool(string $track, bool $cssOnly): array
{
    if ($track === 'pm') return cc_fallback_pm();
    if ($track === 'algorithms') return cc_fallback_algorithms();
    if ($track === 'design_systems') return cc_fallback_design_systems();
    $pool = cc_fallback_challenges();
    if ($cssOnly) {
        $pool = array_values(array_filter($pool, static function ($c): bool {
            return (string)($c['language'] ?? '') === 'css';
        }));
    }
    return $pool;
}

// ---------------------------------------------------------------- generation

function cc_extract_json_object(string $content): ?array
{
    $content = trim($content);
    if ($content === '') return null;
    $decoded = json_decode($content, true);
    if (is_array($decoded)) return $decoded;
    $start = strpos($content, '{');
    $end = strrpos($content, '}');
    if ($start === false || $end === false || $end <= $start) return null;
    $decoded = json_decode((string)substr($content, (int)$start, (int)($end - $start + 1)), true);
    return is_array($decoded) ? $decoded : null;
}

function cc_llm_json(string $system, string $user, bool $technical, float $temperature = 0.85): array
{
    $res = konvo_anthropic_chat_json(array(
        'model' => konvo_model_for_task('puzzle_generate', array('technical' => $technical)),
        'messages' => array(
            array('role' => 'system', 'content' => $system),
            array('role' => 'user', 'content' => $user),
        ),
        'max_tokens' => 1600,
        'temperature' => $temperature,
    ), 90);

    if (!($res['ok'] ?? false)) {
        return array('ok' => false, 'model_failed' => true, 'error' => (string)($res['error'] ?? 'model call failed'));
    }
    $content = trim((string)($res['body']['choices'][0]['message']['content'] ?? ''));
    $obj = cc_extract_json_object($content);
    if (!is_array($obj)) {
        return array('ok' => false, 'error' => 'model returned non-JSON');
    }
    return array('ok' => true, 'obj' => $obj);
}

function cc_avoid_prompt(array $state, string $track): string
{
    $recentThemes = cc_recent_for_track($state, $track, 'recent_themes', 14);
    $recentSummaries = cc_recent_for_track($state, $track, 'recent_summaries', 14);
    $avoid = '';
    if ($recentThemes !== array()) $avoid .= "Recently used themes to avoid repeating:\n- " . implode("\n- ", $recentThemes) . "\n";
    if ($recentSummaries !== array()) $avoid .= "Recently used titles to avoid repeating:\n- " . implode("\n- ", $recentSummaries) . "\n";
    return trim($avoid) !== '' ? ($avoid . "\nWrite the next one.") : 'Write one.';
}

/**
 * What each conceptual track is about, the diagrams that suit it, and what
 * its questions sound like. PM scenarios have their own generator.
 */
function cc_track_brief(string $track, bool $cssOnly): array
{
    if ($track === 'algorithms') {
        return array(
            'audience' => 'a friendly developer forum',
            'kind' => 'algorithms and data structures',
            'ground' => 'searching trees, shortest paths, graph traversal, sorted versus unsorted lookups, hashing, two pointers, sliding windows, stacks and queues, heaps and priority queues, intervals, greedy choices, dynamic programming intuition, recursion, sorting tradeoffs, and caching',
            'questions' => 'what is the fastest way to find or do something in the picture, which algorithm or data structure fits and why, roughly how many steps it takes, what changes if the data looks different, or which of two approaches wins and when',
            'example' => 'show a binary search tree and ask what the quickest way to find one number is, how many nodes you would look at, and what would make that search slow',
            'diagrams' => array('tree', 'graph', 'array', 'grid'),
            'prefer_diagram' => true,
            'require_diagram' => true,
            'diagram_example' => '{"type":"tree","caption":"A binary search tree","alt":"A binary search tree with 40 at the root, 20 and 60 below it, and 50 under 60.","nodes":[{"id":"a","label":"40","parent":""},{"id":"b","label":"20","parent":"a","side":"left"},{"id":"c","label":"60","parent":"a","side":"right"},{"id":"d","label":"50","parent":"c","side":"left"}]}',
        );
    }
    if ($track === 'design_systems') {
        return array(
            'audience' => 'a friendly forum where designers and front-end developers hang out',
            'kind' => 'design systems',
            'ground' => 'layering and naming design tokens, theming and dark mode, color contrast and accessibility, spacing and type scales, component options and variants, states, documentation, versioning and deprecation, contribution and governance, and adoption',
            'questions' => 'which option you would pick and why, which layer should change, what breaks if a team does it the other way, how you would roll a change out, or what a naming choice costs later',
            'example' => 'show primitive color tokens feeding semantic tokens feeding a component, and ask which tokens should change for a dark theme and what goes wrong if you change the other layer',
            'diagrams' => array('swatches', 'graph', 'tree', 'array'),
            'prefer_diagram' => true,
            'require_diagram' => false,
            'diagram_example' => '{"type":"graph","shape":"box","directed":true,"caption":"Where the button color comes from","alt":"blue-600 feeds color-action, which feeds Button.","nodes":[{"id":"p","label":"blue-600","row":0,"col":0},{"id":"s","label":"color-action","row":0,"col":1},{"id":"b","label":"Button","row":0,"col":2}],"edges":[{"from":"p","to":"s"},{"from":"s","to":"b"}]}',
        );
    }
    return array(
        'audience' => 'a friendly web development forum',
        'kind' => $cssOnly ? 'CSS and HTML' : 'web development (CSS, HTML, and how browsers work)',
        'ground' => $cssOnly
            ? 'layout choices, flexbox versus grid, responsive behavior, text overflow, the cascade and specificity, stacking and z-index, layout shift, images and aspect ratios, accessibility, and semantic HTML'
            : 'layout choices, responsive behavior, the cascade, rendering and layout shift, how events travel through the page, loading and performance, caching, accessibility, and semantic HTML',
        'questions' => 'why something happens, which approach you would choose and what it costs, what the browser is doing behind the scenes, or what breaks when the page changes',
        'example' => 'sketch a page layout with a header, sidebars, and a footer, and ask whether grid or flexbox fits better and what changes on a narrow screen',
        'diagrams' => array('graph', 'tree', 'array'),
        'prefer_diagram' => false,
        'require_diagram' => false,
        'diagram_example' => '{"type":"tree","caption":"Where the clicked button sits","alt":"body contains ul, which contains two li elements; the second holds a button.","nodes":[{"id":"b","label":"body","parent":""},{"id":"u","label":"ul","parent":"b"},{"id":"l1","label":"li","parent":"u"},{"id":"l2","label":"li","parent":"u"},{"id":"x","label":"button","parent":"l2"}]}',
    );
}

function cc_generate_conceptual(array $state, string $track, bool $cssOnly): array
{
    $b = cc_track_brief($track, $cssOnly);
    $system = "You write conceptual {$b['kind']} challenges for {$b['audience']}. Nobody writes code: people answer in plain words.\n"
        . "Each challenge sets up one small, concrete situation, " . ($b['prefer_diagram'] ? 'usually shown as a picture, ' : 'with a picture when it helps, ')
        . "and asks an open-ended question about it: {$b['questions']}.\n"
        . "For example: {$b['example']}.\n\n"
        . "HARD RULES:\n"
        . "- Never ask the reader to write, implement, build, refactor, or paste code, pseudocode, a function, a snippet, CSS, a token file, or a solution. No function signatures, no starter stubs, no line counts, no \"your implementation\", and do not ask people to pick a programming language.\n"
        . "- The question starts with words like what, why, which, how many, or would you, and it can be answered in a few sentences of plain English.\n"
        . "- Open-ended, but there is a strong answer that a later reveal can explain. Put it in answer, which is never posted with the challenge.\n"
        . "- Small: setup is 1 to 3 sentences, then one main question (it may have a short follow-up), then 0 to 2 nudges. A nudge is a short question that helps people think without giving the answer away.\n"
        . ($b['require_diagram']
            ? "- Always include a diagram: the question is about the picture. Never set diagram to none.\n"
            : "- Include a diagram whenever the situation has structure (layers, a tree, a flow, colors, a scale). If you use none, do not mention a diagram or picture anywhere.\n")
        . "- If you include a diagram, the setup and question must match it exactly: same labels, same numbers. Double-check any count, path, or result in answer against the diagram.\n"
        . ($track === 'coding' && $cssOnly ? "- Stick to CSS and HTML. Do not make it about JavaScript, scripts, events, or frameworks.\n" : '')
        . ($track !== 'coding' ? "- Do not make it about JavaScript or any framework, and never involve a browser API.\n" : '')
        . "- Draw from: {$b['ground']}.\n"
        . "- Do not mention code at all, not even to say none is needed; the post adds that line itself.\n"
        . "- Plain words, no em dash.\n\n"
        . cc_diagram_prompt($b['diagrams']) . "\n\n"
        . "Return ONLY JSON:\n"
        . '{"title_summary":"2 to 4 words, Title Case","setup":"1 to 3 sentences","question":"the open-ended question","nudges":["short question"],"diagram":' . $b['diagram_example'] . ',"answer":"3 to 5 sentences: the strong answer and why","theme":"2 to 4 word topic label"'
        . ($track === 'coding' ? ',"topic_language":"css|html|js|general"' : '') . '}';

    $gen = cc_llm_json($system, cc_avoid_prompt($state, $track), true);
    if (empty($gen['ok'])) return $gen;
    $obj = $gen['obj'];

    $summary = trim((string)($obj['title_summary'] ?? ''));
    $setup = cc_no_em_dash((string)($obj['setup'] ?? ''));
    $question = cc_no_em_dash((string)($obj['question'] ?? ''));
    if ($summary === '' || $question === '') {
        return array('ok' => false, 'error' => 'model JSON missing title_summary or question');
    }
    $diagramRaw = isset($obj['diagram']) && is_array($obj['diagram']) ? $obj['diagram'] : null;
    $wantsDiagram = is_array($diagramRaw) && !in_array(strtolower(trim((string)($diagramRaw['type'] ?? 'none'))), array('', 'none'), true);
    $lang = strtolower(trim((string)($obj['topic_language'] ?? '')));
    return array(
        'ok' => true,
        'challenge' => array(
            'language' => $track === 'coding' ? (in_array($lang, array('js', 'javascript'), true) ? 'js' : 'css') : '',
            'title_summary' => $summary,
            'setup' => $setup,
            'question' => $question,
            'nudges' => cc_clean_list($obj['nudges'] ?? array(), 2),
            'diagram' => $wantsDiagram ? $diagramRaw : null,
            'answer' => cc_no_em_dash((string)($obj['answer'] ?? '')),
            'theme' => trim((string)($obj['theme'] ?? '')),
            '_origin' => 'llm',
        ),
    );
}

/** The diagram instructions, or nothing when the helper isn't installed. */
function cc_diagram_prompt(array $types): string
{
    return function_exists('konvo_diagram_prompt')
        ? konvo_diagram_prompt($types)
        : 'diagram: always {"type":"none"}.';
}

function cc_generate_pm(array $state): array
{
    $system = "You write situational product management questions for a friendly forum where developers, designers, and PMs hang out.\n"
        . "Each one puts the reader in the PM's seat in a specific, realistic situation and asks them to make a call.\n\n"
        . "REQUIREMENTS:\n"
        . "- Situational, not a quiz or a definition: a concrete product, a concrete team, real numbers, and a real constraint such as a deadline, headcount, revenue, or a stakeholder. The reader should feel the tension.\n"
        . "- Open-ended, but a strong answer has a clear shape. List the 3 to 5 critical elements a strong answer must cover in critical_elements (for example: who is affected and how badly, what data to check first, the tradeoff being made, who to talk to, how to communicate the decision, what to measure afterwards). They stay private and are used to ask follow-up questions, so never hint at them in the situation, facts, or question.\n"
        . "- Short: the situation in 2 to 3 sentences starting with \"You're the PM for\", 3 or 4 facts with concrete numbers, then one clear decision question.\n"
        . "- No generic textbook prompts like 'how would you prioritize features'. No coding or engineering trivia. No real company or product names.\n"
        . "- Vary the domain: consumer apps, B2B tools, internal platforms, marketplaces, hardware, health, education, games, fintech, travel.\n"
        . "Do not use an em dash anywhere.\n\n"
        . "Return ONLY JSON:\n"
        . '{"title_summary":"2 to 5 words, Title Case","situation":"You\'re the PM for ...","known":["fact",".."],"decision":"one question","critical_elements":["..",".."],"strong_answer":"2 to 4 sentences on what a strong answer covers","theme":"2 to 4 word topic label"}';

    $gen = cc_llm_json($system, cc_avoid_prompt($state, 'pm'), false, 0.9);
    if (empty($gen['ok'])) return $gen;
    $obj = $gen['obj'];

    $summary = trim((string)($obj['title_summary'] ?? ''));
    $situation = cc_no_em_dash((string)($obj['situation'] ?? ''));
    $decision = cc_no_em_dash((string)($obj['decision'] ?? ''));
    if ($summary === '' || $situation === '' || $decision === '') {
        return array('ok' => false, 'error' => 'model JSON missing title_summary, situation, or decision');
    }
    return array(
        'ok' => true,
        'challenge' => array(
            'language' => '',
            'title_summary' => $summary,
            'situation' => $situation,
            'known' => cc_clean_list($obj['known'] ?? array(), 5),
            'decision' => $decision,
            'critical_elements' => cc_clean_list($obj['critical_elements'] ?? array(), 6),
            'strong_answer' => cc_no_em_dash((string)($obj['strong_answer'] ?? '')),
            'theme' => trim((string)($obj['theme'] ?? '')),
            '_origin' => 'llm',
        ),
    );
}

function cc_generate_for_track(array $state, string $track, bool $cssOnly): array
{
    return $track === 'pm' ? cc_generate_pm($state) : cc_generate_conceptual($state, $track, $cssOnly);
}

/** Everything a challenge shows readers, for the code-writing and JavaScript checks. */
function cc_public_text(array $c): string
{
    $parts = array((string)($c['title_summary'] ?? ''), (string)($c['setup'] ?? ''), (string)($c['question'] ?? ''),
        (string)($c['situation'] ?? ''), (string)($c['decision'] ?? ''));
    foreach (array('nudges', 'known') as $k) {
        foreach ((array)($c[$k] ?? array()) as $v) $parts[] = (string)$v;
    }
    return trim(implode("\n", array_filter($parts, 'strlen')));
}

/**
 * The forum write path refuses posts with stray HTML or unfenced code. Check
 * the draft now, so a bad draft is retried instead of failing at post time.
 */
function cc_publish_gate_reason(string $raw): string
{
    if (!function_exists('konvo_prepare_code_markdown')) return '';
    $res = konvo_prepare_code_markdown($raw);
    return !empty($res['ok']) ? '' : 'would fail the code-format gate: ' . (string)($res['error'] ?? '');
}

/** Empty string when the generated challenge is usable, otherwise why it isn't. */
function cc_reject_reason(array $c, string $track, bool $cssOnly, array $recentLower): string
{
    $summary = strtolower(cc_clean_title_summary((string)($c['title_summary'] ?? ''), (int)cc_track_meta($track)['max_title_words']));
    if ($summary === '') return 'empty title';
    if (in_array($summary, $recentLower, true)) return 'repeats a recent title';
    $public = cc_public_text($c);
    if (function_exists('konvo_text_asks_for_code')) {
        $why = konvo_text_asks_for_code($public);
        if ($why !== '') return 'not conceptual: ' . $why;
    }
    if ($track === 'pm') {
        if (count((array)($c['known'] ?? array())) < 2) return 'scenario needs at least two facts';
        if (count((array)($c['critical_elements'] ?? array())) < 3) return 'scenario needs at least three critical elements';
        return cc_publish_gate_reason(cc_build_raw($c, $track));
    }
    $question = trim((string)($c['question'] ?? ''));
    if ($question === '' || substr($question, -1) !== '?') return 'needs an open question';
    if (trim((string)($c['answer'] ?? '')) === '') return 'needs a reference answer for the reveal';
    $diagramMd = '';
    if (($c['diagram'] ?? null) === null) {
        if (!empty(cc_track_brief($track, $cssOnly)['require_diagram'])) return 'needs a picture';
        if (preg_match('/\b(?:diagram|picture|illustration|image|shown|below|above|drawn)\b/i', cc_public_text($c))) return 'mentions a picture it does not include';
    }
    if (($c['diagram'] ?? null) !== null) {
        $d = function_exists('konvo_diagram_clean') ? konvo_diagram_clean($c['diagram']) : null;
        if ($d === null) return 'diagram is invalid';
        $probe = konvo_diagram_markdown($d, '', 'preview');
        if ($probe['mode'] === 'none') return 'diagram failed to render';
        $diagramMd = (string)$probe['markdown'];
    }
    $gate = cc_publish_gate_reason(cc_build_raw($c, $track, $diagramMd));
    if ($gate !== '') return $gate;
    if ($track === 'coding') {
        if ($cssOnly && (cc_norm_lang((string)($c['language'] ?? '')) === 'js' || cc_text_is_js($public))) return 'CSS only today';
        return '';
    }
    if (cc_text_is_js($public)) return 'task is about JavaScript';
    return '';
}

/**
 * Generate, check, and retry (twice for the conceptual tracks, once for PM).
 * A model failure or too many rejected drafts fall back to the hand-written
 * pool for the track.
 */
function cc_pick_challenge(array $state, string $track = 'coding', bool $cssOnly = false): array
{
    $recentLower = array_map('strtolower', cc_recent_for_track($state, $track, 'recent_summaries', 40));
    $errors = array();
    for ($try = 0; $try < ($track === 'pm' ? 2 : 3); $try++) {
        $gen = cc_generate_for_track($state, $track, $cssOnly);
        if (empty($gen['ok']) || !is_array($gen['challenge'] ?? null)) {
            $errors[] = (string)($gen['error'] ?? 'generation failed');
            if (!empty($gen['model_failed'])) break;
            continue;
        }
        $why = cc_reject_reason($gen['challenge'], $track, $cssOnly, $recentLower);
        if ($why === '') {
            $c = $gen['challenge'];
            $c['_rejected'] = $errors;
            return $c;
        }
        $errors[] = $why;
    }
    $pool = cc_fallback_pool($track, $cssOnly);
    shuffle($pool);
    $pick = $pool[0];
    $maxWords = (int)cc_track_meta($track)['max_title_words'];
    foreach ($pool as $c) {
        if (!in_array(strtolower(cc_clean_title_summary((string)$c['title_summary'], $maxWords)), $recentLower, true)) {
            $pick = $c;
            break;
        }
    }
    $pick['_origin'] = 'fallback';
    $pick['_rejected'] = $errors;
    return $pick;
}

/** 'js' or 'non_js', for the daily topic mix. */
function cc_mix_kind(array $challenge, string $track): string
{
    if ($track === 'pm') return 'non_js';
    if ($track === 'coding' && cc_norm_lang((string)($challenge['language'] ?? '')) === 'js') return 'js';
    return cc_text_is_js(cc_public_text($challenge)) ? 'js' : 'non_js';
}

// ------------------------------------------------------------------ the post

function cc_title_case_word(string $w): string
{
    $w = trim($w);
    if ($w === '') return '';
    $upper = strtoupper($w);
    if (in_array($upper, array('CSS', 'JS', 'DOM', 'API', 'HTML', 'JSON', 'SQL', 'UI', 'UX', 'URL', 'PM', 'B2B', 'MVP', 'KPI', 'SLA', 'LRU', 'BFS', 'DFS'), true)) return $upper;
    return strtoupper(substr($w, 0, 1)) . substr($w, 1);
}

function cc_clean_title_summary(string $summary, int $maxWords = 3): string
{
    $summary = trim(preg_replace('/[^A-Za-z0-9 \-]/', ' ', $summary) ?? $summary);
    $summary = trim(preg_replace('/\s+/', ' ', $summary) ?? $summary);
    if ($summary === '') return '';
    $words = array_slice(explode(' ', $summary), 0, max(1, $maxWords));
    $out = array();
    foreach ($words as $w) {
        $t = cc_title_case_word($w);
        if ($t !== '') $out[] = $t;
    }
    return implode(' ', $out);
}

function cc_build_pm_raw(array $c): string
{
    $lines = array();
    $lines[] = "*A situational PM question. You're in the PM's seat, and there's a call to make.*";
    $lines[] = '';
    $lines[] = '**The situation:** ' . trim((string)($c['situation'] ?? ''));
    $known = isset($c['known']) && is_array($c['known']) ? $c['known'] : array();
    if ($known !== array()) {
        $lines[] = '';
        $lines[] = '**What you know:**';
        foreach ($known as $k) {
            $lines[] = '- ' . trim((string)$k);
        }
    }
    $lines[] = '';
    $lines[] = '**Your call:** ' . trim((string)($c['decision'] ?? ''));
    $lines[] = '';
    $lines[] = "There's no single right answer. Reply with what you'd do and why, and I'll follow up with a question or two.";
    return trim(implode("\n", $lines));
}

/**
 * Body of a conceptual challenge. $diagramMd is the picture (an uploaded
 * image, or its plain-text fallback), already rendered by the caller.
 */
function cc_build_raw(array $challenge, string $track = 'coding', string $diagramMd = ''): string
{
    if ($track === 'pm') return cc_build_pm_raw($challenge);
    $fmt = static function (string $s): string {
        return function_exists('konvo_format_inline_code') ? konvo_format_inline_code($s) : $s;
    };

    $lines = array();
    $setup = trim((string)($challenge['setup'] ?? ''));
    if ($setup !== '') {
        $lines[] = $fmt($setup);
        $lines[] = '';
    }
    if (trim($diagramMd) !== '') {
        $lines[] = trim($diagramMd);
        $lines[] = '';
    }
    $lines[] = '**The question:** ' . $fmt(trim((string)($challenge['question'] ?? '')));
    $nudges = isset($challenge['nudges']) && is_array($challenge['nudges']) ? $challenge['nudges'] : array();
    if ($nudges !== array()) {
        $lines[] = '';
        $lines[] = '**Things to think about:**';
        foreach ($nudges as $n) {
            $lines[] = '- ' . $fmt(trim((string)$n));
        }
    }
    $lines[] = '';
    $lines[] = "No code needed. Reply with how you'd reason it out, in plain words. I'll share how I'd think about it in about a day.";
    return trim(implode("\n", $lines));
}

function cc_post_topic_once(string $botUsername, string $title, string $raw, int $categoryId): array
{
    return konvo_community_write(rtrim(KONVO_BASE_URL, '/') . '/posts.json', [
        'Content-Type: application/json', 'Api-Key: ' . KONVO_API_KEY, 'Api-Username: ' . $botUsername,
    ], ['title' => $title, 'raw' => $raw, 'category' => $categoryId]) + ['category_id' => $categoryId];
}

/**
 * Post in the track's category. If the forum refuses that category (403, 404,
 * 422), try once more in web dev. A timeout or 5xx is never retried: the first
 * request may have created the topic, and a retry would post it twice.
 */
function cc_post_topic(string $botUsername, string $title, string $raw, int $categoryId = 0): array
{
    $webdev = (int)KONVO_WEBDEV_CATEGORY_ID;
    $categoryId = $categoryId > 0 ? $categoryId : $webdev;
    $res = cc_post_topic_once($botUsername, $title, $raw, $categoryId);
    if (!$res['ok'] && $categoryId !== $webdev && in_array((int)$res['status'], array(403, 404, 422), true)) {
        $retry = cc_post_topic_once($botUsername, $title, $raw, $webdev);
        $retry['category_fallback_from'] = $categoryId;
        $retry['first_status'] = (int)$res['status'];
        return $retry;
    }
    return $res;
}

// ---------------------------------------------------------------- entry point

$providedKey = isset($_GET['key']) ? (string)$_GET['key'] : '';
if (KONVO_SECRET === '') {
    cc_out(500, array('ok' => false, 'error' => 'DISCOURSE_WEBHOOK_SECRET is not configured on the server.'));
}
if ($providedKey === '' || !cc_safe_hash_equals(KONVO_SECRET, $providedKey)) {
    cc_out(403, array('ok' => false, 'error' => 'Forbidden', 'hint' => 'Pass ?key=YOUR_SECRET'));
}
if (KONVO_API_KEY === '') {
    cc_out(500, array('ok' => false, 'error' => 'DISCOURSE_API_KEY is not configured on the server.'));
}
if (KONVO_ANTHROPIC_API_KEY === '') {
    cc_out(500, array('ok' => false, 'error' => 'ANTHROPIC_API_KEY is not configured on the server.'));
}

$dryRun = isset($_GET['dry_run']) && (string)$_GET['dry_run'] === '1';
$force = isset($_GET['force']) && (string)$_GET['force'] === '1';
$uploadPreview = $dryRun && isset($_GET['upload_preview']) && (string)$_GET['upload_preview'] === '1';

$allowNewTopicsEnv = strtolower(trim((string)getenv('KONVO_ALLOW_NEW_TOPICS')));
$allowNewTopics = in_array($allowNewTopicsEnv, array('1', 'true', 'yes', 'on'), true);
if (!$dryRun && !$allowNewTopics && !$force) {
    cc_out(200, array(
        'ok' => true,
        'posted' => false,
        'reason' => 'new_topic_creation_disabled',
        'hint' => 'Set KONVO_ALLOW_NEW_TOPICS=1 or pass force=1 to override.',
    ));
}

$state = cc_load_state();
$tracks = cc_tracks();
$trackParam = trim((string)($_GET['track'] ?? ''));
$rotate = $trackParam === '';
if ($rotate) {
    $trackIndex = max(0, (int)($state['track_index'] ?? 0));
    $track = $tracks[$trackIndex % count($tracks)];
} else {
    $track = cc_norm_track($trackParam);
    if ($track === '') {
        cc_out(400, array('ok' => false, 'error' => 'Unknown track.', 'tracks' => array('pm', 'algorithms', 'design_systems', 'coding')));
    }
}
$meta = cc_track_meta($track);

// The coding track keeps the original "Coding Challenge - #N" numbering. The
// other tracks count from #1 on their own.
$lastNumber = $track === 'coding'
    ? (int)($state['last_number'] ?? 0)
    : (int)($state['track_numbers'][$track] ?? 0);
$nextNumber = max(1, $lastNumber + 1);

// Only the coding track can write JavaScript, and only into a free daily slot.
$cssOnly = false;
$mixSlot = null;
$mixReserved = false;
if ($track === 'coding' && function_exists('konvo_mix_reserve_js')) {
    if ($dryRun) {
        $mixSlot = function_exists('konvo_mix_status') ? konvo_mix_status() : array();
        $cssOnly = isset($mixSlot['js_used'], $mixSlot['cap']) && (int)$mixSlot['js_used'] >= (int)$mixSlot['cap'];
    } else {
        $mixSlot = konvo_mix_reserve_js('coding_challenge');
        $mixReserved = !empty($mixSlot['reserved']);
        $cssOnly = empty($mixSlot['ok']) && !$force;
    }
} elseif ($dryRun && function_exists('konvo_mix_status')) {
    $mixSlot = konvo_mix_status();
}
$mixReleaseIfHeld = static function () use (&$mixReserved): void {
    if ($mixReserved && function_exists('konvo_mix_release')) {
        konvo_mix_release('coding_challenge');
        $mixReserved = false;
    }
};

$bot = cc_pick_bot_for_track($bots, $track);
$challenge = cc_pick_challenge($state, $track, $cssOnly);

// Posting a canned challenge while the API is down produces repeats (the
// fallback pool is only four items) and burns a challenge number for content
// nobody wrote. Stay quiet instead and let the next cron slot try again.
if ((string)($challenge['_origin'] ?? '') === 'fallback'
    && function_exists('konvo_anthropic_unavailable') && konvo_anthropic_unavailable()) {
    $lastFailure = function_exists('konvo_anthropic_last_failure') ? konvo_anthropic_last_failure() : array();
    $mixReleaseIfHeld();
    cc_out(200, array(
        'ok' => true,
        'posted' => false,
        'reason' => 'model_unavailable',
        'detail' => (string)($lastFailure['error'] ?? ''),
        'status' => (int)($lastFailure['status'] ?? 0),
        'hint' => 'Skipped rather than posting a canned challenge. Will retry on the next scheduled run.',
    ));
}

$summary = cc_clean_title_summary((string)($challenge['title_summary'] ?? ''), (int)$meta['max_title_words']);
$title = $meta['label'] . ' - #' . $nextNumber . ($summary !== '' ? (': ' . $summary) : '');

// Draw the picture. A real run uploads it as the posting bot; if the upload
// fails, the post carries a plain-text drawing instead of skipping.
$diagram = ($track !== 'pm' && function_exists('konvo_diagram_clean')) ? konvo_diagram_clean($challenge['diagram'] ?? null) : null;
$diagramOut = $diagram !== null
    ? konvo_diagram_markdown($diagram, (string)($bot['username'] ?? ''), $dryRun ? ($uploadPreview ? 'preview_upload' : 'preview') : 'post')
    : array('markdown' => '', 'mode' => 'none', 'svg' => '', 'error' => '');
$raw = cc_build_raw($challenge, $track, (string)$diagramOut['markdown']);
$mixKind = cc_mix_kind($challenge, $track);

if ($dryRun) {
    $preview = array(
        'title' => $title,
        'track' => $track,
        'category_id' => (int)$meta['category_id'],
        'language' => (string)($challenge['language'] ?? ''),
        'theme' => (string)($challenge['theme'] ?? ''),
        'origin' => (string)($challenge['_origin'] ?? ''),
        'rejected_drafts' => isset($challenge['_rejected']) && is_array($challenge['_rejected']) ? $challenge['_rejected'] : array(),
        'mix_kind' => $mixKind,
        'css_only' => $cssOnly,
        'raw_preview' => $raw,
    );
    if ($track !== 'pm') {
        $preview['reveal_notes'] = array('answer' => (string)($challenge['answer'] ?? ''));
        $preview['diagram'] = array(
            'type' => $diagram !== null ? (string)$diagram['type'] : 'none',
            'mode' => (string)$diagramOut['mode'],
            'url' => (string)($diagramOut['url'] ?? ''),
            'error' => (string)$diagramOut['error'],
            'text' => $diagram !== null ? konvo_diagram_text($diagram) : '',
            'svg' => (string)$diagramOut['svg'],
        );
    }
    if ($track === 'pm') {
        $preview['coach_notes'] = array(
            'critical_elements' => isset($challenge['critical_elements']) && is_array($challenge['critical_elements']) ? $challenge['critical_elements'] : array(),
            'strong_answer' => (string)($challenge['strong_answer'] ?? ''),
        );
    }
    cc_out(200, array(
        'ok' => true,
        'dry_run' => true,
        'action' => 'would_post_' . $meta['kind'],
        'bot' => $bot,
        'rotation' => array('tracks' => $tracks, 'next_index' => (int)($state['track_index'] ?? 0), 'rotates' => $rotate),
        'topic' => $preview,
        'topic_mix' => $mixSlot,
    ));
}

$postRes = cc_post_topic((string)$bot['username'], $title, $raw, (int)$meta['category_id']);
if (!$postRes['ok']) {
    $mixReleaseIfHeld();
    cc_out(500, array(
        'ok' => false,
        'error' => 'Failed to post ' . $meta['label'] . ' topic.',
        'track' => $track,
        'status' => (int)($postRes['status'] ?? 0),
        'curl_error' => (string)($postRes['error'] ?? ''),
        'response' => $postRes['body'],
        'raw' => (string)($postRes['raw'] ?? ''),
    ));
}

$topicId = (int)($postRes['body']['topic_id'] ?? 0);
$postNumber = (int)($postRes['body']['post_number'] ?? 1);
$postedCategory = (int)($postRes['category_id'] ?? $meta['category_id']);

if (function_exists('konvo_mix_record')) {
    konvo_mix_record('coding_challenge', $mixKind, $topicId, $title, array('track' => $track));
    $mixReserved = false;
}

// The coach needs the scenario and its private notes to write follow-ups.
if ($track === 'pm' && $topicId > 0 && function_exists('konvo_pmc_save_scenario')) {
    try {
        konvo_pmc_save_scenario($topicId, array(
            'title' => $title,
            'number' => $nextNumber,
            'bot' => (string)($bot['username'] ?? ''),
            'situation' => (string)($challenge['situation'] ?? ''),
            'known' => isset($challenge['known']) && is_array($challenge['known']) ? $challenge['known'] : array(),
            'decision' => (string)($challenge['decision'] ?? ''),
            'critical_elements' => isset($challenge['critical_elements']) && is_array($challenge['critical_elements']) ? $challenge['critical_elements'] : array(),
            'strong_answer' => (string)($challenge['strong_answer'] ?? ''),
            'theme' => (string)($challenge['theme'] ?? ''),
            'origin' => (string)($challenge['_origin'] ?? ''),
        ));
    } catch (\Throwable $e) {
    }
}

// The reveal reads the reference answer and a text version of the picture,
// since it can't see the uploaded image.
if ($track !== 'pm' && $topicId > 0) {
    $notes = isset($state['reveal_notes']) && is_array($state['reveal_notes']) ? $state['reveal_notes'] : array();
    $notes[(string)$topicId] = array(
        'track' => $track,
        'title' => $title,
        'setup' => (string)($challenge['setup'] ?? ''),
        'question' => (string)($challenge['question'] ?? ''),
        'diagram_alt' => $diagram !== null ? (string)$diagram['alt'] : '',
        'diagram_text' => $diagram !== null ? konvo_diagram_text($diagram) : '',
        'answer' => (string)($challenge['answer'] ?? ''),
        'posted_at' => time(),
    );
    $state['reveal_notes'] = array_slice($notes, -40, null, true);
}

// Only advance the counters after a successful post, so a failed run does not
// burn a number or skip a track.
if ($track === 'coding') {
    $recentSummaries = cc_recent_vals($state, 'recent_summaries', 40);
    array_unshift($recentSummaries, $summary);
    $recentThemes = cc_recent_vals($state, 'recent_themes', 40);
    array_unshift($recentThemes, trim((string)($challenge['theme'] ?? '')));
    $state['last_number'] = $nextNumber;
    $state['recent_summaries'] = array_slice(array_values(array_unique(array_filter($recentSummaries))), 0, 40);
    $state['recent_themes'] = array_slice(array_values(array_unique(array_filter($recentThemes))), 0, 40);
} else {
    $recentSummaries = cc_recent_for_track($state, $track, 'recent_summaries', 40);
    array_unshift($recentSummaries, $summary);
    $recentThemes = cc_recent_for_track($state, $track, 'recent_themes', 40);
    array_unshift($recentThemes, trim((string)($challenge['theme'] ?? '')));
    if (!isset($state['track_numbers']) || !is_array($state['track_numbers'])) $state['track_numbers'] = array();
    if (!isset($state['recent_summaries_by_track']) || !is_array($state['recent_summaries_by_track'])) $state['recent_summaries_by_track'] = array();
    if (!isset($state['recent_themes_by_track']) || !is_array($state['recent_themes_by_track'])) $state['recent_themes_by_track'] = array();
    $state['track_numbers'][$track] = $nextNumber;
    $state['recent_summaries_by_track'][$track] = array_slice(array_values(array_unique(array_filter($recentSummaries))), 0, 40);
    $state['recent_themes_by_track'][$track] = array_slice(array_values(array_unique(array_filter($recentThemes))), 0, 40);
}
if ($rotate) {
    $state['track_index'] = (max(0, (int)($state['track_index'] ?? 0)) + 1) % count($tracks);
}
$state['last_track'] = $track;
$state['last_posted_at'] = time();
$state['last_topic_id'] = $topicId;
cc_save_state($state);
try {
    if (is_file(__DIR__ . '/konvo_engagement_lib.php')) {
        require_once __DIR__ . '/konvo_engagement_lib.php';
        if (function_exists('konvo_eng_log_action')) {
            konvo_eng_log_action(array(
                'type' => 'challenge',
                'track' => $track,
                'bot' => (string)($bot['username'] ?? ''),
                'topic_id' => (int)$topicId,
                'post_number' => (int)$postNumber,
                'number' => (int)$nextNumber,
                'title' => (string)$title,
                'language' => (string)($challenge['language'] ?? ''),
                'origin' => (string)($challenge['_origin'] ?? ''),
                'diagram' => (string)$diagramOut['mode'],
            ));
        }
    }
} catch (\Throwable $e) {
}

cc_out(200, array(
    'ok' => true,
    'posted' => true,
    'action' => 'posted_' . $meta['kind'],
    'track' => $track,
    'topic_url' => rtrim(KONVO_BASE_URL, '/') . '/t/' . $topicId . '/' . $postNumber,
    'topic_id' => $topicId,
    'number' => $nextNumber,
    'title' => $title,
    'category_id' => $postedCategory,
    'bot' => $bot,
    'language' => (string)($challenge['language'] ?? ''),
    'origin' => (string)($challenge['_origin'] ?? ''),
    'diagram' => array('mode' => (string)$diagramOut['mode'], 'error' => (string)$diagramOut['error']),
));
