<?php

/*
 * Browser-callable quiz answer worker. Despite the file name it reveals:
 * - the answer to the bots' multiple-choice quizzes (JS, Algorithms, and
 *   Design Systems), about a day after each quiz posts;
 * - the solution to Spot the Bug and to the Coding, Algorithms, and Design
 *   Systems challenges, grading every human attempt first.
 * PM Scenarios are never revealed; konvo_pm_coach_lib.php follows up on them.
 *
 * Example:
 * https://www.kirupa.com/konvo_js_quiz_answer_worker.php?key=YOUR_SECRET&dry_run=1
 * https://www.kirupa.com/konvo_js_quiz_answer_worker.php?key=YOUR_SECRET
 * https://www.kirupa.com/konvo_js_quiz_answer_worker.php?key=YOUR_SECRET&force=1
 * https://www.kirupa.com/konvo_js_quiz_answer_worker.php?key=YOUR_SECRET&topic_id=12345&force=1
 */

declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

if (!function_exists('js_quiz_answer_internal_error_out')) {
    function js_quiz_answer_internal_error_out(string $message, int $status = 500): void
    {
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
            http_response_code($status);
        }
        echo json_encode(array('ok' => false, 'error' => $message), JSON_UNESCAPED_SLASHES);
        exit;
    }
}

set_exception_handler(static function (\Throwable $e): void {
    $where = basename((string)$e->getFile()) . ':' . (int)$e->getLine();
    $msg = trim((string)$e->getMessage());
    if ($msg === '') $msg = 'Unhandled exception';
    js_quiz_answer_internal_error_out('JS quiz answer exception: ' . $msg . ' [' . $where . ']', 500);
});

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if (!is_array($err)) return;
    $type = (int)($err['type'] ?? 0);
    if (!in_array($type, array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) return;
    $msg = trim((string)($err['message'] ?? 'Fatal error'));
    $file = basename((string)($err['file'] ?? ''));
    $line = (int)($err['line'] ?? 0);
    js_quiz_answer_internal_error_out('JS quiz answer fatal: ' . $msg . ' [' . $file . ':' . $line . ']', 500);
});

$signatureHelper = __DIR__ . '/konvo_signature_helper.php';
if (is_file($signatureHelper)) {
    require_once $signatureHelper;
}
require_once __DIR__ . '/kirupa_article_helper.php';
require_once __DIR__ . '/konvo_link_helper.php';
require_once __DIR__ . '/konvo_anthropic_client.php';
require_once __DIR__ . '/konvo_code_format_helper.php';

$jsqaModelRouter = __DIR__ . '/konvo_model_router.php';
if (is_file($jsqaModelRouter)) {
    require_once $jsqaModelRouter;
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
if (!defined('KONVO_TZ')) define('KONVO_TZ', trim((string)(getenv('KONVO_TIMEZONE') ?: 'America/Los_Angeles')));

@date_default_timezone_set(KONVO_TZ);

function out_json($code, $data)
{
    if (function_exists('http_response_code')) {
        http_response_code((int)$code);
    }
    echo json_encode($data, JSON_UNESCAPED_SLASHES);
    exit;
}

function safe_hash_equals($a, $b)
{
    $a = (string)$a;
    $b = (string)$b;
    if (function_exists('hash_equals')) {
        return hash_equals($a, $b);
    }
    if (strlen($a) !== strlen($b)) {
        return false;
    }
    $res = 0;
    $len = strlen($a);
    for ($i = 0; $i < $len; $i++) {
        $res |= ord($a[$i]) ^ ord($b[$i]);
    }
    return $res === 0;
}

function js_quiz_state_path()
{
    $dir = __DIR__ . '/.konvo_state';
    if (!is_dir($dir)) {
        @mkdir($dir, 0775, true);
    }
    return $dir . '/js_quiz_daily_state.json';
}

function js_quiz_load_state()
{
    $path = js_quiz_state_path();
    if (!is_file($path)) return array();
    $raw = @file_get_contents($path);
    if (!is_string($raw) || trim($raw) === '') return array();
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : array();
}

function js_quiz_save_state($state)
{
    if (!is_array($state)) return;
    @file_put_contents(js_quiz_state_path(), json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
}

function jsqa_call_api(string $url, array $headers, ?array $payload = null): array
{
    if ($payload !== null && preg_match('~/posts(?:\.json)?$~', parse_url($url, PHP_URL_PATH) ?: '')) {
        return konvo_community_write($url, $headers, $payload);
    }
    if (!function_exists('curl_init')) {
        return array('ok' => false, 'status' => 0, 'error' => 'curl_init unavailable', 'body' => null, 'raw' => '');
    }

    $ch = curl_init($url);
    $opts = array(
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 35,
    );
    if ($payload !== null) {
        $opts[CURLOPT_POST] = true;
        $opts[CURLOPT_POSTFIELDS] = json_encode($payload, JSON_UNESCAPED_SLASHES);
    }
    curl_setopt_array($ch, $opts);
    $body = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false || $error !== '') {
        return array('ok' => false, 'status' => 0, 'error' => $error, 'body' => null, 'raw' => '');
    }

    $decoded = json_decode((string)$body, true);
    return array(
        'ok' => $status >= 200 && $status < 300,
        'status' => $status,
        'error' => '',
        'body' => is_array($decoded) ? $decoded : null,
        'raw' => (string)$body,
    );
}

function normalize_signature_once($text, $name)
{
    $candidates = function_exists('konvo_signature_name_candidates')
        ? konvo_signature_name_candidates((string)$name)
        : array((string)$name);
    if (!is_array($candidates) || count($candidates) === 0) {
        $candidates = array((string)$name);
    }

    $lines = preg_split('/\R/', trim((string)$text));
    if (!is_array($lines)) $lines = array();
    while (!empty($lines)) {
        $last = trim((string)end($lines));
        $matched = false;
        foreach ($candidates as $candidate) {
            if (preg_match('/^' . preg_quote((string)$candidate, '/') . '\\.?$/i', $last)) {
                $matched = true;
                break;
            }
        }
        if ($last === '' || $matched) {
            array_pop($lines);
            continue;
        }
        break;
    }
    $body = trim(implode("\n", $lines));
    foreach ($candidates as $candidate) {
        $body = preg_replace('/\s+' . preg_quote((string)$candidate, '/') . '\\.?$/i', '', (string)$body);
    }
    $body = trim((string)$body);
    if ($body === '') return '';
    return $body;
}

function jsqa_pick_pending_index($pending, $now, $force, $topicFilter)
{
    if (!is_array($pending) || count($pending) === 0) {
        return -1;
    }

    $bestIdx = -1;
    $bestDue = PHP_INT_MAX;
    foreach ($pending as $idx => $item) {
        if (!is_array($item)) continue;
        $answeredAt = (int)($item['answered_at'] ?? 0);
        if ($answeredAt > 0) continue;

        $topicId = (int)($item['topic_id'] ?? 0);
        if ($topicFilter > 0 && $topicId !== $topicFilter) continue;

        $dueAt = (int)($item['due_at'] ?? 0);
        if ($dueAt <= 0) {
            $createdAt = (int)($item['created_at'] ?? 0);
            $dueAt = $createdAt > 0 ? ($createdAt + (24 * 60 * 60)) : $now;
        }
        if (!$force && $dueAt > $now) continue;

        if ($dueAt < $bestDue) {
            $bestDue = $dueAt;
            $bestIdx = (int)$idx;
        }
    }
    return $bestIdx;
}

function jsqa_topic_has_answer_marker(array $topic, string $botUsername, int $quizPostNumber): array
{
    $posts = $topic['post_stream']['posts'] ?? array();
    if (!is_array($posts)) {
        return array('found' => false, 'post_number' => 0);
    }
    $bot = strtolower(trim($botUsername));
    foreach ($posts as $post) {
        if (!is_array($post)) continue;
        $pn = (int)($post['post_number'] ?? 0);
        if ($pn <= $quizPostNumber) continue;
        $u = strtolower(trim((string)($post['username'] ?? '')));
        if ($u !== $bot) continue;
        $raw = trim((string)($post['raw'] ?? ''));
        if ($raw === '') {
            $cooked = (string)($post['cooked'] ?? '');
            if ($cooked !== '') {
                $raw = trim(html_entity_decode(strip_tags($cooked), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            }
        }
        // Matches "JS Quiz answer:", "Algorithms Quiz answer:", and "Design Systems Quiz answer:".
        if ($raw !== '' && stripos($raw, 'Quiz answer:') !== false) {
            return array('found' => true, 'post_number' => $pn);
        }
    }
    return array('found' => false, 'post_number' => 0);
}

function jsqa_is_bot_user($username): bool
{
    $u = strtolower(trim((string)$username));
    $bots = array('baymax', 'kirupabot', 'vaultboy', 'mechaprime', 'yoshiii', 'bobamilk', 'wafflefries', 'quelly', 'sora', 'sarah_connor', 'ellen1979', 'arthurdent', 'hariseldon');
    return in_array($u, $bots, true);
}

function jsqa_post_text(array $post): string
{
    $raw = trim((string)($post['raw'] ?? ''));
    if ($raw !== '') return $raw;
    $cooked = (string)($post['cooked'] ?? '');
    if ($cooked === '') return '';
    $plain = html_entity_decode(strip_tags($cooked), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $plain = preg_replace('/\s+/', ' ', $plain) ?? $plain;
    return trim((string)$plain);
}

/**
 * Human replies to the challenge, oldest first, so "who got it first" is simply
 * the earliest correct entry.
 */
function jsqa_collect_human_attempts(array $topicBody, int $challengePostNumber): array
{
    $posts = isset($topicBody['post_stream']['posts']) && is_array($topicBody['post_stream']['posts'])
        ? $topicBody['post_stream']['posts']
        : array();
    $out = array();
    foreach ($posts as $post) {
        if (!is_array($post)) continue;
        $pn = (int)($post['post_number'] ?? 0);
        if ($pn <= $challengePostNumber) continue;
        $username = trim((string)($post['username'] ?? ''));
        if ($username === '' || jsqa_is_bot_user($username)) continue;
        $text = jsqa_post_text($post);
        if ($text === '') continue;
        $out[] = array(
            'username' => $username,
            'post_number' => $pn,
            'text' => $text,
            'created_at' => trim((string)($post['created_at'] ?? '')),
            'ts' => (int)strtotime((string)($post['created_at'] ?? '')),
        );
    }
    usort($out, function ($a, $b) {
        if ($a['ts'] === $b['ts']) return $a['post_number'] <=> $b['post_number'];
        return $a['ts'] <=> $b['ts'];
    });
    return $out;
}

/**
 * Grade every human attempt in one model call.
 * Returns [post_number => ['is_attempt'=>bool,'correct'=>bool,'why_wrong'=>string]].
 * A failure here is non-fatal: the reveal still posts, just without a scoreboard.
 */
function jsqa_grading_rule(string $kind): string
{
    if (jsqa_is_build_challenge($kind)) {
        return "- correct: is their reasoning sound and does it land on a strong answer to the question? These challenges are conceptual and open-ended, so judge the idea, not the wording: a different but valid approach counts, naming one of several equally good answers (like one of two tied shortest paths) counts, getting the main answer right counts even if they skip a side part of the question, and nobody is expected to write code. Older challenges may have asked for code; a working code answer still counts if its idea is right. Missing a minor detail in otherwise solid reasoning still counts as correct.\n";
    }
    return "- correct: does their answer substantively match the correct answer? It does not need to be word for word, and partial-but-right reasoning counts as correct. When more than one answer is valid (a tie, or two equally good fixes), naming any valid one counts. Be fair, not pedantic.\n";
}

/**
 * Grade every human attempt, giving people the benefit of the doubt: anyone a first
 * pass marks wrong gets a second, independent look, and either pass can credit them.
 * A small model grading once called kirupa's correct S-A-T answer (t/684220) "close".
 */
function jsqa_grade_attempts(string $challenge, string $correctAnswer, array $attempts, string $kind = 'spot_the_bug'): array
{
    $grades = jsqa_grade_attempts_once($challenge, $correctAnswer, $attempts, $kind);
    $doubt = array_filter($grades, static function ($g) { return !empty($g['is_attempt']) && empty($g['correct']); });
    if ($doubt === array()) return $grades;
    foreach (jsqa_grade_attempts_once($challenge, $correctAnswer, $attempts, $kind) as $pn => $g) {
        if (isset($doubt[$pn]) && !empty($g['is_attempt']) && !empty($g['correct'])) {
            $grades[$pn]['correct'] = true;
            $grades[$pn]['why_wrong'] = '';
        }
    }
    return $grades;
}

function jsqa_grade_attempts_once(string $challenge, string $correctAnswer, array $attempts, string $kind = 'spot_the_bug'): array
{
    if ($attempts === array()) return array();

    $lines = array();
    foreach ($attempts as $i => $a) {
        $lines[] = ($i + 1) . '. @' . $a['username'] . ": " . mb_substr($a['text'], 0, 500);
    }

    $system = "You are grading answers to a challenge on a friendly developer forum.\n"
        . "You are given the challenge, a reference answer, and numbered replies from people.\n"
        . "For each reply decide:\n"
        . "- is_attempt: did they actually try to answer, or were they just chatting/welcoming/joking?\n"        . "- If their answer names something the reference answer calls valid (one of several tied options, one of the accepted approaches), it is correct, even if they skipped a side question or explained it differently.\n"
        . "- Judge the final answer they give, not their method: a correct final answer (the right path, option, or fix) is correct even when they reached it another way or mentioned a simpler method.\n"
        . "- Work the challenge out yourself from the post and the picture. The reference answer can miss things; when a reply's final answer is right by your own working (for example, it names a route that ties for shortest), it is correct.\n"
        . jsqa_grading_rule($kind)
        . "- why_wrong: only when they attempted and got it wrong, at most 12 friendly words on what they missed, written to them (\"you\"). Empty string otherwise.\n"
        . "- credit: for every attempt, the specific thing they got right, at most 12 words, starting with a verb and written about them (\"spotted that both routes tie at 6\"). Empty only if nothing was right.\n"
        . "Return ONLY JSON: {\"grades\": [{\"n\": 1, \"is_attempt\": true, \"correct\": false, \"why_wrong\": \"...\", \"credit\": \"...\"}]} with one entry per numbered reply.";

    $user = "Challenge:\n{$challenge}\n\nCorrect answer:\n{$correctAnswer}\n\nReplies:\n" . implode("\n", $lines) . "\n\nGrade each reply.";

    $res = konvo_anthropic_chat_json(array(
        'model' => konvo_runtime_writer_model(),
        'messages' => array(
            array('role' => 'system', 'content' => $system),
            array('role' => 'user', 'content' => $user),
        ),
        'max_tokens' => 2048,
        // Grading people by name has to be fair, so the grader gets a little room to think.
        'reasoning_effort' => 'low',
        'temperature' => 0.2,
    ), 90);

    if (!($res['ok'] ?? false)) return array();
    $content = trim((string)($res['body']['choices'][0]['message']['content'] ?? ''));
    if ($content === '') return array();

    $obj = json_decode($content, true);
    if (!is_array($obj)) {
        $a = strpos($content, '{');
        $b = strrpos($content, '}');
        if ($a !== false && $b !== false && $b > $a) {
            $obj = json_decode(substr($content, (int)$a, (int)($b - $a + 1)), true);
        }
    }
    if (!is_array($obj) || !isset($obj['grades']) || !is_array($obj['grades'])) return array();

    $out = array();
    foreach ($obj['grades'] as $g) {
        if (!is_array($g)) continue;
        $n = (int)($g['n'] ?? 0);
        if ($n < 1 || $n > count($attempts)) continue;
        $out[(int)$attempts[$n - 1]['post_number']] = array(
            'is_attempt' => (bool)($g['is_attempt'] ?? false),
            'correct' => (bool)($g['correct'] ?? false),
            'why_wrong' => trim((string)($g['why_wrong'] ?? '')),
            'credit' => trim((string)($g['credit'] ?? '')),
        );
    }
    return $out;
}

/**
 * Markdown scoreboard: who was right, who was first, and why wrong answers missed.
 */
function jsqa_build_scoreboard(array $attempts, array $grades): array
{
    if ($attempts === array() || $grades === array()) return array('markdown' => '', 'first' => '');

    // One person can post several guesses; credit them once, at their earliest
    // correct attempt. Without this the scoreboard reads "@sock, @sock, @sock".
    $correct = array();
    $wrong = array();
    $seenCorrect = array();
    $seenWrong = array();
    foreach ($attempts as $a) {
        $g = $grades[(int)$a['post_number']] ?? null;
        if (!is_array($g) || empty($g['is_attempt'])) continue; // ignore chit-chat
        $uKey = strtolower((string)$a['username']);
        if (!empty($g['correct'])) {
            if (isset($seenCorrect[$uKey])) continue;
            $seenCorrect[$uKey] = true;
            $correct[] = $a;
        } else {
            if (isset($seenWrong[$uKey])) continue;
            $seenWrong[$uKey] = true;
            $wrong[] = array('attempt' => $a, 'why' => (string)$g['why_wrong'], 'credit' => (string)($g['credit'] ?? ''));
        }
    }
    // Someone who eventually got it right should not also be listed as wrong.
    $wrong = array_values(array_filter($wrong, function ($w) use ($seenCorrect) {
        return !isset($seenCorrect[strtolower((string)$w['attempt']['username'])]);
    }));
    if ($correct === array() && $wrong === array()) return array('markdown' => '', 'first' => '');

    // A short, friendly shout-out that names everyone who played.
    $names = static function (array $list): string {
        $at = array_map(static function ($u) { return '@' . $u; }, $list);
        if (count($at) <= 1) return implode('', $at);
        return implode(', ', array_slice($at, 0, -1)) . ' and ' . end($at);
    };
    $lines = array('');
    if ($correct !== array()) {
        $first = $correct[0]; // attempts are oldest-first
        $who = array_map(static function ($c) { return (string)$c['username']; }, $correct);
        $lines[] = count($who) === 1
            ? '@' . $first['username'] . ' got it, nice one :trophy:'
            : $names($who) . ' got it, and @' . $first['username'] . ' was first :trophy:';
    } else {
        $lines[] = 'Thanks for taking a swing at this one.';
    }
    foreach (array_slice($wrong, 0, 3) as $w) {
        // Credit what they got right first. "Close!" is only for a miss with nothing to credit.
        $short = static function (string $t): string {
            $t = preg_split('/(?<=[.!?;:])\s+/', trim($t))[0] ?? '';
            return rtrim(mb_strlen($t) > 110 ? mb_substr($t, 0, mb_strrpos(mb_substr($t, 0, 110), ' ') ?: 110) : $t, ' .,;:');
        };
        $credit = $short((string)($w['credit'] ?? ''));
        $why = $short((string)$w['why']);
        $lines[] = '@' . $w['attempt']['username'] . ($credit !== ''
            ? ' ' . lcfirst($credit) . ', nice :k_thumb:'
            : ($why !== '' ? ', close! ' . ucfirst($why) . '.' : ', close!'));
    }

    return array(
        'markdown' => implode("\n", $lines),
        'first' => $correct !== array() ? (string)$correct[0]['username'] : '',
    );
}

// ---------------------------------------------------------------------------
// Global "first correct answer" leaderboard.
// ---------------------------------------------------------------------------

function jsqa_leaderboard_path(): string
{
    $dir = __DIR__ . '/.konvo_state';
    if (!is_dir($dir)) @mkdir($dir, 0775, true);
    return $dir . '/quiz_first_answer_leaderboard.json';
}

function jsqa_leaderboard_empty(): array
{
    return array('counts' => array(), 'counted_topics' => array(), 'total_awarded' => 0, '_unreadable' => false);
}

/**
 * The tally is an accumulator, never recomputed from the forum: deleting posts
 * or a topic ageing out of latest.json can never reduce it.
 *
 * The real risk is the state file itself. A missing file legitimately means
 * "no wins yet", but an unreadable or malformed one must NOT be treated that
 * way: writing a fresh board over it would silently erase every past win. In
 * that case the board is flagged unreadable and awarding refuses to persist.
 */
function jsqa_load_leaderboard(): array
{
    $empty = jsqa_leaderboard_empty();
    $p = jsqa_leaderboard_path();
    if (!is_file($p)) return $empty; // genuinely new board

    $raw = @file_get_contents($p);
    $bad = $empty;
    $bad['_unreadable'] = true;

    $unreadable = (!is_string($raw) || trim($raw) === '');
    $d = $unreadable ? null : json_decode($raw, true);
    if ($unreadable || !is_array($d) || !isset($d['counts']) || !is_array($d['counts'])) {
        // Preserve the damaged file once for forensics. Guarded so repeated runs
        // do not litter the state directory with copies.
        if (glob($p . '.corrupt.*') === array()) {
            @copy($p, $p . '.corrupt.' . date('Ymd-His'));
        }
        return $bad;
    }

    if (!isset($d['counted_topics']) || !is_array($d['counted_topics'])) $d['counted_topics'] = array();
    if (!isset($d['total_awarded'])) {
        $sum = 0;
        foreach ($d['counts'] as $row) {
            if (is_array($row)) $sum += (int)($row['wins'] ?? 0);
        }
        $d['total_awarded'] = $sum;
    }
    $d['_unreadable'] = false;
    return $d;
}

function jsqa_leaderboard_total(array $board): int
{
    $sum = 0;
    foreach (($board['counts'] ?? array()) as $row) {
        if (is_array($row)) $sum += (int)($row['wins'] ?? 0);
    }
    return $sum;
}

/**
 * Atomic, monotonic save. Writes to a temp file and renames, so a crash cannot
 * leave a half-written board behind, and refuses any write that would lower the
 * running total.
 */
function jsqa_save_leaderboard(array $board): bool
{
    if (!empty($board['_unreadable'])) return false;

    $path = jsqa_leaderboard_path();
    $newTotal = jsqa_leaderboard_total($board);

    $onDisk = jsqa_load_leaderboard();
    if (empty($onDisk['_unreadable'])) {
        $oldTotal = jsqa_leaderboard_total($onDisk);
        if ($newTotal < $oldTotal) {
            return false; // never let the tally go backwards
        }
    } elseif (is_file($path)) {
        // On-disk board is unreadable (already backed up on load). Never
        // overwrite it with a fresh board - that would erase the real history.
        return false;
    }

    $board['total_awarded'] = $newTotal;
    unset($board['_unreadable']);

    $tmp = $path . '.tmp.' . getmypid();
    $json = json_encode($board, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if (!is_string($json)) return false;
    if (@file_put_contents($tmp, $json, LOCK_EX) === false) return false;
    if (!@rename($tmp, $path)) {
        @unlink($tmp);
        return false;
    }
    return true;
}

/**
 * Award a win. Keyed by topic so a re-run can never double-count someone.
 * Returns the updated board without writing when $persist is false, so a dry
 * run previews the same numbers the live post would show.
 */
function jsqa_award_first(array $board, string $username, int $topicId, bool $persist): array
{
    $username = trim($username);
    if ($username === '' || $topicId <= 0) return $board;
    // Refuse to build on a board we could not read; awarding here would later be
    // written out as a brand new board and erase the real history.
    if (!empty($board['_unreadable'])) return $board;
    if (in_array($topicId, array_map('intval', $board['counted_topics']), true)) return $board;

    $key = strtolower($username);
    if (!isset($board['counts'][$key]) || !is_array($board['counts'][$key])) {
        $board['counts'][$key] = array('display' => $username, 'wins' => 0);
    }
    $board['counts'][$key]['display'] = $username;
    $board['counts'][$key]['wins'] = (int)$board['counts'][$key]['wins'] + 1;
    // Keep every awarded topic id. Trimming this list would let a very old topic
    // be awarded a second time if its answer post were ever removed.
    $board['counted_topics'][] = $topicId;

    if ($persist) {
        jsqa_save_leaderboard($board);
    }
    return $board;
}

function jsqa_render_leaderboard(array $board, int $limit = 10): string
{
    $counts = isset($board['counts']) && is_array($board['counts']) ? $board['counts'] : array();
    if ($counts === array()) return '';

    $rows = array();
    foreach ($counts as $key => $row) {
        if (!is_array($row)) continue;
        $wins = (int)($row['wins'] ?? 0);
        if ($wins < 1) continue;
        $rows[] = array('name' => (string)($row['display'] ?? $key), 'wins' => $wins);
    }
    if ($rows === array()) return '';

    usort($rows, function ($a, $b) {
        if ($a['wins'] === $b['wins']) return strcasecmp($a['name'], $b['name']);
        return $b['wins'] <=> $a['wins'];
    });
    $total = count($rows);
    $rows = array_slice($rows, 0, max(1, $limit));

    $parts = array();
    foreach (array_slice($rows, 0, 3) as $r) $parts[] = '@' . $r['name'] . ' ' . $r['wins'];
    $lines = array('', 'First-answer leaderboard: ' . implode(' · ', $parts));
    return implode("\n", $lines);
}

/**
 * The "Go deeper" link under a quiz answer. A JavaScript quiz keeps the loose
 * keyword match it always had. Other subjects only link the quiz's own source,
 * and only when it is a kirupa.com article listed in llms.txt. The keyword
 * matcher counts substrings, so for these subjects it pairs a token naming
 * question with "Sort Names Alphabetically". No link beats a wrong one.
 */
function jsqa_go_deeper_article(array $item, string $text, bool $isJs): ?array
{
    if ($isJs) {
        return function_exists('kirupa_find_relevant_article') ? kirupa_find_relevant_article($text, 1) : null;
    }
    $src = trim((string)($item['quiz_source_url'] ?? ''));
    if ($src === '' || !preg_match('#^https?://www\.kirupa\.com/#i', $src)
        || !function_exists('kirupa_fetch_llms_links') || !function_exists('kirupa_normalize_url_key')) {
        return null;
    }
    $want = kirupa_normalize_url_key($src);
    foreach (kirupa_fetch_llms_links() as $link) {
        if (kirupa_normalize_url_key((string)($link['url'] ?? '')) === $want) {
            return $link;
        }
    }
    return null;
}

function jsqa_build_answer_raw(array $item, string $signature, string $scoreboard = ''): string
{
    $answerIndex = (int)($item['answer_index'] ?? 1);
    if ($answerIndex < 1) $answerIndex = 1;
    $letters = array(1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D');
    $letter = isset($letters[$answerIndex]) ? $letters[$answerIndex] : (string)$answerIndex;
    if (preg_match('/^\s*([A-D])[.)]/', (string)($item['answer_option'] ?? ''), $own)) $letter = $own[1];
    $answerOption = trim((string)preg_replace('/^\s*[A-D][.)]\s*/', '', (string)($item['answer_option'] ?? '')));
    if ($answerOption === '') $answerOption = 'Option ' . $answerIndex;
    $subject = trim((string)($item['quiz_subject'] ?? ''));
    $isJs = $subject === '' || $subject === 'js';
    $label = trim((string)($item['quiz_label'] ?? ''));
    if ($label === '') $label = 'JS Quiz';
    $explanation = trim((string)($item['explanation'] ?? ''));
    if ($explanation === '') {
        $explanation = $isJs
            ? 'The correct choice follows JavaScript execution order, scope, and runtime semantics in this snippet.'
            : 'The correct choice is the one that holds up once you work through the scenario step by step.';
    }
    $topicTitle = trim((string)($item['topic_title'] ?? ''));
    $quizTitle = trim((string)($item['quiz_title'] ?? ''));
    $explanation = (string)jsqa_voice_solution(array('why' => $explanation), (string)($item['bot_username'] ?? 'BayMax'), $quizTitle)['why'];
    $articleUrl = '';
    $articleTitle = '';
    $article = jsqa_go_deeper_article($item, $topicTitle . "\n" . $quizTitle . "\n" . $explanation, $isJs);
    if (is_array($article) && isset($article['url'])) {
        $articleUrl = trim((string)$article['url']);
        $articleTitle = trim((string)($article['title'] ?? ''));
    }

    $lines = array();
    $lines[] = '**' . $label . ' answer:** ' . $letter . ', ' . rtrim($answerOption, '.') . '.';
    $lines[] = '';
    $lines[] = $explanation;
    if ($articleUrl !== '') {
        $lines[] = '';
        $lines[] = 'More on this:';
        $lines[] = $articleUrl;
    }
    $body = implode("\n", $lines);
    if (trim($scoreboard) !== '') {
        $body .= "\n" . $scoreboard;
    }

    return normalize_signature_once($body, $signature);
}

// ---------------------------------------------------------------------------
// Spot the Bug reveal.
//
// Unlike the JS quiz, the Spot the Bug worker deliberately stores no answer
// (its prompt forbids including one), so there is nothing to look up. The
// reveal therefore works the bug out from the posted snippet, grades whoever
// guessed, and posts once per topic ~24h after it went up.
// ---------------------------------------------------------------------------

if (!defined('JSQA_SPOT_ANSWER_MARKER')) define('JSQA_SPOT_ANSWER_MARKER', '**Spot the Bug answer:**');

/**
 * Titles the bots generate for challenge topics we are allowed to answer.
 * Spot the Bug and the Coding, Algorithms, and Design Systems challenges share
 * the whole reveal pipeline: same grading, same scoreboard, same leaderboard.
 * "PM Scenario - #N" is deliberately left out. Those have no single answer;
 * the posting bot follows up on replies instead (konvo_pm_coach_lib.php).
 */
function jsqa_challenge_title_pattern(): string
{
    return '/(?:spot\s+the\s+bug|coding\s+challenge|algorithms\s+challenge|design\s+systems\s+challenge)\s*-\s*#\d+/i';
}

function jsqa_is_challenge_title($title): bool
{
    return (bool)preg_match(jsqa_challenge_title_pattern(), trim((string)$title));
}

function jsqa_challenge_kind(string $title): string
{
    if (preg_match('/algorithms\s+challenge/i', $title)) return 'algorithms_challenge';
    if (preg_match('/design\s+systems\s+challenge/i', $title)) return 'design_systems_challenge';
    return (stripos($title, 'coding challenge') !== false) ? 'coding_challenge' : 'spot_the_bug';
}

/**
 * Every kind except Spot the Bug is a conceptual challenge: an open-ended
 * question answered in plain words, with many valid answers. (The name is
 * historical; these challenges used to ask people to build something.)
 */
function jsqa_is_build_challenge(string $kind): bool
{
    return substr($kind, -10) === '_challenge';
}

/**
 * The challenge worker's private notes for a topic: its reference answer and a
 * text version of the picture, which the reveal can't see as an image.
 */
function jsqa_load_reveal_notes(int $topicId): array
{
    // Challenges keep notes in their own state; Spot the Bug keeps the bug its checker found.
    foreach (array('coding_challenge_state.json', 'spot_the_bug_state.json') as $file) {
        $path = __DIR__ . '/.konvo_state/' . $file;
        if ($topicId <= 0 || !is_file($path)) continue;
        $state = json_decode((string)@file_get_contents($path), true);
        $notes = is_array($state) && isset($state['reveal_notes'][(string)$topicId]) ? $state['reveal_notes'][(string)$topicId] : null;
        if (is_array($notes)) return $notes;
    }
    return array();
}

/**
 * Facts a script can check for certain in a Spot the Bug snippet, handed to the solver
 * as hints. Post 858603 looked up #led, which the page never defined, and the reveal
 * blamed a harmless `if (on = !on)` instead.
 */
function jsqa_static_hints(string $opText): string
{
    preg_match_all('/\bid\s*=\s*["\']([^"\']+)["\']/i', $opText, $ids);
    $have = array_flip($ids[1]);
    $missing = array();
    if (preg_match_all('/getElementById\(\s*["\']([^"\']+)["\']\s*\)|querySelector(?:All)?\(\s*["\']#([\w-]+)["\']\s*\)/', $opText, $m, PREG_SET_ORDER)) {
        foreach ($m as $hit) {
            $id = ($hit[1] ?? '') !== '' ? $hit[1] : ($hit[2] ?? '');
            if ($id !== '' && !isset($have[$id]) && preg_match('/<(?:body|div|span|button|p|section|main)\b/i', $opText)) $missing[$id] = true;
        }
    }
    return $missing ? "\n\nTHE BUG, checked by a script: the script looks up the id " . implode(', ', array_map(static function ($i) {
        return '"' . $i . '"';
    }, array_keys($missing))) . ", but the HTML has no element with that id, so the lookup returns null and the first use of it throws. "
        . "Your answer must name this bug, and the fix must add the missing element (for example <span id=\"" . array_key_first($missing) . "\"></span>)." : '';
}

/**
 * Why a Spot the Bug solution can't be the answer, or ''. Post 858633 "fixed" the
 * bug by repeating the buggy line, so a fix must change at least one line of the snippet.
 */
function jsqa_fix_problem(string $opText, array $solution): string
{
    if (trim((string)($solution['bug'] ?? '')) === '') return 'no bug named';
    if (preg_match('/no element with that id/', jsqa_static_hints($opText)) && preg_match('/the id "([^"]+)"/', jsqa_static_hints($opText), $id)
        && !str_contains((string)($solution['fix'] ?? '') . ' ' . (string)($solution['bug'] ?? ''), $id[1])) {
        return 'it missed that the page has no element with id "' . $id[1] . '"';
    }
    $fix = trim((string)($solution['fix'] ?? ''));
    if ($fix === '') return 'no fix';
    if (preg_match('/\s(?:->|=>|\x{2192})\s.*\b(?:if|const|let|var|function|<)\b/u', $fix) && !preg_match('/=>\s*\{/', $fix)) {
        return 'the fix is a before/after note instead of corrected code';
    }
    $norm = static function (string $line): string { return preg_replace('/\s+/', '', $line) ?? $line; };
    preg_match_all('/```[^\n]*\n(.*?)```/s', $opText, $m);
    $original = array_flip(array_filter(array_map($norm, explode("\n", implode("\n", $m[1] ?: array($opText))))));
    foreach (explode("\n", $fix) as $line) {
        $n = $norm($line);
        if ($n !== '' && !isset($original[$n])) return '';
    }
    return 'the fix repeats the original code, so it does not change anything';
}

/**
 * Route totals a script can work out from a challenge's "S --2--> A" diagram text.
 * t/684220's reveal left out that both routes cost 6, and its grader then told
 * kirupa he missed the tie he had pointed out. Returns [] when the text isn't a graph.
 */
function jsqa_graph_routes(string $diagramText): array
{
    if (!preg_match_all('/^\s*([A-Za-z0-9]+)\s*-+\s*(\d+(?:\.\d+)?)\s*-+>\s*([A-Za-z0-9]+)\s*$/m', $diagramText, $m, PREG_SET_ORDER)) return array();
    $edges = array();
    $in = array();
    $nodes = array();
    foreach ($m as $e) {
        $edges[$e[1]][] = array($e[3], (float)$e[2]);
        $in[$e[3]] = true;
        $nodes[$e[1]] = $nodes[$e[3]] = true;
    }
    $start = isset($nodes['S']) ? 'S' : (array_values(array_diff(array_keys($nodes), array_keys($in)))[0] ?? '');
    $target = isset($nodes['T']) ? 'T' : (array_values(array_diff(array_keys($nodes), array_keys($edges)))[0] ?? '');
    if ($start === '' || $target === '' || $start === $target) return array();
    $routes = array();
    $walk = static function (string $at, array $path, array $weights) use (&$walk, &$routes, $edges, $target) {
        if (count($routes) >= 12) return;
        if ($at === $target) { $routes[] = array('path' => $path, 'weights' => $weights, 'total' => array_sum($weights)); return; }
        foreach ($edges[$at] ?? array() as $e) {
            if (in_array($e[0], $path, true)) continue;
            $walk($e[0], array_merge($path, array($e[0])), array_merge($weights, array($e[1])));
        }
    };
    $walk($start, array($start), array());
    if (!$routes) return array();
    $best = min(array_column($routes, 'total'));
    $num = static function (float $n): string { return rtrim(rtrim(number_format($n, 2, '.', ''), '0'), '.'); };
    $parts = array();
    $shortest = array();
    foreach ($routes as $r) {
        $name = implode('->', $r['path']);
        $parts[] = $name . ' is ' . implode(' + ', array_map($num, $r['weights'])) . ' = ' . $num($r['total']);
        if ($r['total'] == $best) $shortest[] = $name;
    }
    $sentence = count($parts) === 1 ? $parts[0] . '.'
        : implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts) . ', so '
            . (count($shortest) > 1 ? 'they tie at ' . $num($best) . '.' : $shortest[0] . ' wins at ' . $num($best) . '.');
    return array('sentence' => ucfirst($sentence), 'best' => $num($best), 'shortest' => $shortest, 'tie' => count($shortest) > 1,
        'edges' => count($m));
}

function jsqa_reveal_notes_prompt(array $notes): string
{
    $out = '';
    $routes = jsqa_graph_routes((string)($notes['diagram_text'] ?? ''));
    if ($routes) {
        $out .= "\n\nRoute totals, checked by a script: " . $routes['sentence'] . ' The picture has ' . $routes['edges'] . ' edges.'
            . ($routes['tie'] ? ' Any of the tied routes is a correct answer.' : '');
    }
    if (trim((string)($notes['diagram_alt'] ?? '')) !== '') $out .= "\n\nThe picture in the post: " . trim((string)$notes['diagram_alt']);
    if (trim((string)($notes['diagram_text'] ?? '')) !== '') $out .= "\n\nThe picture drawn as text:\n" . trim((string)$notes['diagram_text']);
    if (trim((string)($notes['answer'] ?? '')) !== '') $out .= "\n\nReference notes from the challenge author:\n" . trim((string)$notes['answer']);
    if (trim((string)($notes['bug'] ?? '')) !== '') $out .= "\n\nThe bug a checker found when the puzzle was posted (verify it): " . trim((string)$notes['bug']);
    if (trim((string)($notes['retry'] ?? '')) !== '') $out .= "\n\nA previous answer was wrong: " . trim((string)$notes['retry']) . " Look again.";
    return $out;
}

function jsqa_topic_has_spot_answer(array $topicBody): bool
{
    $posts = isset($topicBody['post_stream']['posts']) && is_array($topicBody['post_stream']['posts'])
        ? $topicBody['post_stream']['posts']
        : array();
    foreach ($posts as $post) {
        if (!is_array($post)) continue;
        // Deliberately author-agnostic. Keying this on "was it a bot" meant an
        // answer posted under a non-bot name was invisible to the check, and the
        // worker re-answered the same topic every hour.
        $txt = jsqa_post_text($post);
        if (strpos($txt, 'Spot the Bug answer') !== false) return true;
        if (strpos($txt, 'Challenge solution') !== false || strpos($txt, 'Challenge answer') !== false) return true;
    }
    return false;
}

/**
 * Only ever reveal on challenges the bots actually set: the generated format is
 * "Spot the bug - #N: Title". A human thread that merely mentions spotting a bug
 * is not ours to answer, and must never be posted into under their name.
 */
function jsqa_is_bot_authored_challenge(string $title, string $opUsername): bool
{
    if (!jsqa_is_bot_user($opUsername)) return false;
    return jsqa_is_challenge_title($title);
}

/**
 * Oldest un-revealed Spot the Bug topic that is at least $minAgeSecs old.
 */
function jsqa_find_spot_target(array $headers, int $minAgeSecs, int $topicFilter = 0): ?array
{
    $latest = jsqa_call_api(rtrim(KONVO_BASE_URL, '/') . '/latest.json?order=created', $headers, null);
    if (!$latest['ok'] || !is_array($latest['body'])) return null;
    $topics = $latest['body']['topic_list']['topics'] ?? array();
    if (!is_array($topics)) return null;

    $now = time();
    $candidates = array();
    foreach ($topics as $t) {
        if (!is_array($t)) continue;
        $topicId = (int)($t['id'] ?? 0);
        if ($topicId <= 0) continue;
        if ($topicFilter > 0 && $topicId !== $topicFilter) continue;
        if (!jsqa_is_challenge_title((string)($t['title'] ?? ''))) continue;
        if (!empty($t['closed']) || !empty($t['archived'])) continue;
        if (isset($t['visible']) && !$t['visible']) continue;

        $createdTs = (int)strtotime((string)($t['created_at'] ?? ''));
        if ($createdTs <= 0) continue;
        if ($topicFilter <= 0 && ($now - $createdTs) < $minAgeSecs) continue;

        $candidates[] = array('topic_id' => $topicId, 'created_ts' => $createdTs, 'title' => (string)($t['title'] ?? ''));
    }
    if ($candidates === array()) return null;

    usort($candidates, function ($a, $b) { return $a['created_ts'] <=> $b['created_ts']; });

    foreach ($candidates as $c) {
        $detail = jsqa_call_api(rtrim(KONVO_BASE_URL, '/') . '/t/' . (int)$c['topic_id'] . '.json', $headers, null);
        if (!$detail['ok'] || !is_array($detail['body'])) continue;
        if (!empty($GLOBALS['replay'])) {
            $kept = array();
            foreach ($detail['body']['post_stream']['posts'] ?? array() as $p) {
                if (is_array($p) && preg_match('/(?:Spot the Bug|Challenge) answer|Challenge solution/', jsqa_post_text($p))) break;
                $kept[] = $p;
            }
            $detail['body']['post_stream']['posts'] = $kept;
        }
        if (jsqa_topic_has_spot_answer($detail['body'])) continue;
        $posts = $detail['body']['post_stream']['posts'] ?? array();
        if (!is_array($posts) || $posts === array()) continue;
        $op = $posts[0];
        $c['body'] = $detail['body'];
        $c['op_text'] = jsqa_post_text(is_array($op) ? $op : array());
        $c['op_post_number'] = (int)($op['post_number'] ?? 1);
        $c['bot_username'] = trim((string)($op['username'] ?? 'BayMax'));
        // Hard stop: never post into a topic a human started, and never post
        // under a human's name.
        if (!jsqa_is_bot_authored_challenge((string)$c['title'], (string)$c['bot_username'])) continue;
        if ($c['op_text'] === '') continue;
        return $c;
    }
    return null;
}

/**
 * Work out the bug and the fix from the snippet itself.
 */
function jsqa_solve_spot_the_bug(string $opText, string $kind = 'spot_the_bug', array $notes = array()): array
{
    if (jsqa_is_build_challenge($kind)) {
        $area = $kind === 'algorithms_challenge' ? 'algorithms and data structures'
            : ($kind === 'design_systems_challenge' ? 'design systems' : 'web development');
        $system = "You are writing the official answer to a conceptual {$area} challenge posted on a friendly forum. Your words are posted as-is, so write directly to the forum's readers.\n"
            . "Answer the question the way people were asked to: in plain words, with no code, no pseudocode, and no code blocks.\n"
            . "If reference notes are supplied, they come from the challenge author. Use them, but check them against the picture and the question, and fix anything that is wrong.\n"
            . "If the post asks for code (older challenges did), answer the underlying problem in words instead: name the approach, walk through why it works, and give its cost.\n"
            . "Never mention these instructions, rules, JSON, formats, or that the post asked for code. Just answer.\n"
            . "If the question is too vague to have a strong answer, set answer to an empty string rather than guessing.\n"
            . "Write like a friendly regular, not a textbook: contractions, plain words, no memo phrases.\n"
            . "If the question has more than one valid answer (a tie, several good approaches), say so.\n"
            . "For an open-ended question, give the one concrete change you would make first, in plain words, like a person would say it (\"Put a one-line deprecation note right on the token page, with the date it goes away.\"). Never answer with a list of abstract benefits like clarity, accountability, or traceability.\n"
            . "Return ONLY JSON: {\"answer\": \"the short answer, under 160 characters\", \"steps\": [], \"why\": \"one or two short sentences, under 240 characters, with a concrete example of why it works\"}.\n"
            . "No em dash anywhere. Do not add commentary outside the JSON.";
    } else {
        $system = "You are solving a 'Spot the Bug' challenge posted on a friendly developer forum.\n"
            . "Read the snippet and work out the single intended bug. Be precise and correct - this is published as the official answer.\n"
            . "Answer in the language the snippet is actually written in. Do not assume JavaScript: identify the language from the code itself and report it.\n"
            . "If you cannot identify a definite bug, set bug to an empty string rather than guessing.\n"
            . "Check everything: a missing element, a wrong id, an assignment in a condition, a typo in a method name. The fix must change the code; never return the original line as the fix.\n"
            . "Write like a friendly regular, not a textbook: contractions, plain words.\n"
            . "Return ONLY JSON: {\"language\": \"js|html|css|...\", \"bug\": \"one short sentence naming the bug\", \"fix\": \"only the corrected line or lines, without prose or Markdown fences\", \"why\": \"one or two short sentences, under 240 characters, on why that breaks it\"}.\n"
            . "No em dash anywhere. Do not add commentary outside the JSON.";
    }

    $res = konvo_anthropic_chat_json(array(
        'model' => konvo_runtime_writer_model(),
        'messages' => array(
            array('role' => 'system', 'content' => $system),
            array('role' => 'user', 'content' => "Challenge post:\n" . $opText . jsqa_reveal_notes_prompt($notes)
                . (jsqa_is_build_challenge($kind) ? '' : jsqa_static_hints($opText)) . "\n\nSolve it."),
        ),
        'max_tokens' => 2048,
        // The official answer has to be right, so the model gets a little room to think.
        'reasoning_effort' => 'low',
        'temperature' => 0.2,
    ), 90);

    if (!($res['ok'] ?? false)) return array();
    $content = trim((string)($res['body']['choices'][0]['message']['content'] ?? ''));
    if ($content === '') return array();

    $obj = json_decode($content, true);
    if (!is_array($obj)) {
        $a = strpos($content, '{');
        $b = strrpos($content, '}');
        if ($a !== false && $b !== false && $b > $a) {
            $obj = json_decode(substr($content, (int)$a, (int)($b - $a + 1)), true);
        }
    }
    if (!is_array($obj)) return array();
    if (jsqa_is_build_challenge($kind)) {
        // Conceptual answers use their own field names, mapped onto the shape the reveal expects.
        $steps = array();
        foreach ((isset($obj['steps']) && is_array($obj['steps']) ? $obj['steps'] : array()) as $step) {
            $step = trim((string)preg_replace('/^\s*(?:[-*\x{2022}]|\d+[.)])\s*/u', '', is_scalar($step) ? (string)$step : ''));
            if ($step !== '') $steps[] = '- ' . $step;
        }
        // No step list: the answer and one or two sentences of why read like a person.
        return array(
            'language' => '',
            'bug' => trim((string)($obj['answer'] ?? '')),
            'fix' => '',
            'why' => trim((string)($obj['why'] ?? '')),
        );
    }
    return array(
        'language' => trim((string)($obj['language'] ?? '')),
        'bug' => trim((string)($obj['bug'] ?? '')),
        'fix' => trim((string)($obj['fix'] ?? '')),
        'why' => trim((string)($obj['why'] ?? '')),
    );
}

/**
 * Check a quiz's stored answer against the poll before revealing it. The quiz worker
 * now double-checks answers when it writes them, but older quizzes were not checked
 * (684267 stored O(n^2) for two O(n) passes). When a careful re-solve disagrees, the
 * reveal uses the re-solved option and a fresh one-line explanation.
 */
function jsqa_quiz_recheck(string $opRaw, array $item): array
{
    if (!preg_match('/\[poll\b[^\]]*\](.*?)\[\/poll\]/is', $opRaw, $poll)) return $item;
    preg_match_all('/^\s*\*\s+(.+)$/m', $poll[1], $m);
    $options = array_map('trim', $m[1]);
    if (count($options) < 2) return $item;
    $question = trim((string)preg_replace('/\[poll\b.*?\[\/poll\]/is', '', $opRaw));
    $res = konvo_anthropic_chat_json(array(
        'model' => konvo_runtime_writer_model(),
        'max_tokens' => 2048,
        'reasoning_effort' => 'low',
        'messages' => array(
            array('role' => 'system', 'content' => 'Answer a multiple-choice quiz carefully. Return ONLY JSON: {"option": "the exact text of the right option", "why": "one plain sentence, under 200 characters"}.'),
            array('role' => 'user', 'content' => $question . "\n\nOptions:\n" . implode("\n", $options)),
        ),
    ), 60);
    if (empty($res['ok'])) return $item;
    $obj = json_decode(trim((string)($res['body']['choices'][0]['message']['content'] ?? '')), true);
    $pick = is_array($obj) ? trim((string)($obj['option'] ?? '')) : '';
    $norm = static function (string $o): string { return strtolower(trim((string)preg_replace('/^\s*[A-D][.)]\s*/', '', $o))); };
    $stored = $norm((string)($item['answer_option'] ?? ''));
    foreach ($options as $o) {
        if ($pick === '' || $norm($o) !== $norm($pick)) continue;
        if ($norm($o) === $stored || trim((string)($obj['why'] ?? '')) === '') return $item;
        preg_match('/^\s*([A-D])[.)]/', $o, $letter);
        $item['answer_option'] = $o;
        $item['answer_index'] = $letter ? ord($letter[1]) - 64 : (int)($item['answer_index'] ?? 1);
        $item['explanation'] = trim((string)$obj['why']);
        $item['_rechecked'] = true;
        return $item;
    }
    return $item;
}

/** Capitalize a leading plain English word, never a leading identifier like `led`. */
function jsqa_sentence_case(string $text): string
{
    return preg_replace_callback('/^(the|this|that|it|a|an|when|because|both|using|adding|so|each|every|with|without|missing|compare|pick|look|add)\b/', static function ($m) {
        return ucfirst($m[1]);
    }, $text) ?? $text;
}

/**
 * Run the answer's prose fields through the voice gate one by one, before the post
 * is assembled, so a rewrite only ever touches a sentence and never the layout.
 */
function jsqa_voice_solution(array $solution, string $bot, string $context): array
{
    if (!function_exists('konvo_voice_fix')) return $solution;
    foreach (array('bug', 'why') as $field) {
        $text = trim((string)($solution[$field] ?? ''));
        if ($text === '') continue;
        $fixed = konvo_voice_fix($text, 'reply', $context);
        $problems = konvo_voice_problems($fixed, 'reply');
        if ($problems) {
            $rewrite = konvo_voice_rewrite($fixed, $bot, 'reply', $problems, $context);
            if ($rewrite !== '') $fixed = konvo_voice_fix($rewrite, 'reply', $context);
        }
        $solution[$field] = trim((string)preg_replace('/\s*:[a-z0-9_+-]{2,40}:\s*$/i', '', $fixed));
    }
    return $solution;
}

function jsqa_build_spot_answer_raw(array $solution, string $scoreboard, string $signature, string $kind = 'spot_the_bug'): string
{
    // Short and friendly: the answer, the fix (or the walk-through) in a real code block or
    // list, one or two plain sentences of why, then a shout-out to the people who played.
    $lines = array();
    if (jsqa_is_build_challenge($kind)) {
        // Conceptual challenges get a plain-words answer, never a code block.
        $lines[] = '**Challenge answer:** ' . jsqa_sentence_case(trim((string)($solution['bug'] ?? '')));
        $walk = trim((string)($solution['fix'] ?? ''));
        if ($walk !== '' && strpos($walk, '```') === false) {
            $lines[] = '';
            $lines[] = $walk;
        }
    } else {
        $lines[] = JSQA_SPOT_ANSWER_MARKER . ' ' . jsqa_sentence_case(trim((string)($solution['bug'] ?? '')));
        $fix = trim((string)($solution['fix'] ?? ''));
        if ($fix !== '') {
            $lang = preg_replace('/[^a-z0-9+#]/i', '', (string)($solution['language'] ?? ''));
            if ($lang === '') $lang = 'text';
            $lines[] = '';
            $lines[] = 'Here\'s the fix:';
            $lines[] = '';
            $lines[] = konvo_fenced_code($fix, $lang);
        }
    }
    $why = trim((string)($solution['why'] ?? ''));
    if ($why !== '') {
        $lines[] = '';
        $why = preg_replace_callback('/^(the|this|that|it|a|an|when|because|both|using|adding|so|each|every|with|without)\b/', static function ($m) {
            return ucfirst($m[1]);
        }, $why) ?? $why;
        $lines[] = rtrim($why, '.') . '.';
    }
    $lines[0] = rtrim($lines[0], '.') . '.';

    $body = implode("\n", $lines);
    if (trim($scoreboard) !== '') {
        $body .= "\n" . $scoreboard;
    }
    if (function_exists('konvo_format_inline_code')) {
        $body = konvo_format_inline_code($body);
    }
    return normalize_signature_once($body, $signature);
}

$providedKey = isset($_GET['key']) ? (string)$_GET['key'] : '';
if (KONVO_SECRET === '') {
    out_json(500, array('ok' => false, 'error' => 'DISCOURSE_WEBHOOK_SECRET is not configured on the server.'));
}
if ($providedKey === '' || !safe_hash_equals(KONVO_SECRET, $providedKey)) {
    out_json(403, array('ok' => false, 'error' => 'Forbidden', 'hint' => 'Pass ?key=YOUR_SECRET'));
}
if (KONVO_API_KEY === '') {
    out_json(500, array('ok' => false, 'error' => 'DISCOURSE_API_KEY is not configured on the server.'));
}

$dryRun = isset($_GET['dry_run']) && (string)$_GET['dry_run'] === '1';
// replay=1 (dry runs only) re-reveals a topic that already has an answer, as it stood before that answer.
$replay = $dryRun && isset($_GET['replay']) && (string)$_GET['replay'] === '1';
$force = isset($_GET['force']) && (string)$_GET['force'] === '1';
$topicFilter = (int)($_GET['topic_id'] ?? 0);
$now = time();

$state = js_quiz_load_state();
$pending = isset($state['pending_answers']) && is_array($state['pending_answers']) ? $state['pending_answers'] : array();
$pickedIdx = jsqa_pick_pending_index($pending, $now, $force, $topicFilter);

if ($pickedIdx < 0) {
    // No JS quiz answer is due, so look for a Spot the Bug topic that is old
    // enough to reveal. Same hourly cron covers both.
    $spotHeaders = array(
        'Content-Type: application/json',
        'Api-Key: ' . KONVO_API_KEY,
        'Api-Username: BayMax',
    );
    $minAge = $force ? 0 : (24 * 60 * 60);
    $spot = jsqa_find_spot_target($spotHeaders, $minAge, $topicFilter);

    if (!is_array($spot)) {
        out_json(200, array(
            'ok' => true,
            'ignored' => true,
            'reason' => 'nothing_due_for_reveal',
            'pending_count' => count($pending),
            'force' => $force,
            'topic_filter' => $topicFilter,
        ));
    }

    // Post the answer as the bot that set the challenge.
    $spotBot = (string)$spot['bot_username'];
    $spotHeaders[2] = 'Api-Username: ' . $spotBot;

    $spotKind = jsqa_challenge_kind((string)$spot['title']);
    $spotNotes = jsqa_load_reveal_notes((int)$spot['topic_id']);
    $solution = jsqa_solve_spot_the_bug((string)$spot['op_text'], $spotKind, $spotNotes);
    if (!jsqa_is_build_challenge($spotKind) && is_array($solution) && ($fixProblem = jsqa_fix_problem((string)$spot['op_text'], $solution)) !== '') {
        $retryNotes = $spotNotes + array('retry' => 'it said "' . trim((string)($solution['bug'] ?? '')) . '", but ' . $fixProblem . '.');
        $solution = jsqa_solve_spot_the_bug((string)$spot['op_text'], $spotKind, $retryNotes);
        if (is_array($solution) && jsqa_fix_problem((string)$spot['op_text'], $solution) !== '') $solution = array();
    }
    // An open-ended answer gives one change. t/684160 listed four, and a list of nouns reads like a memo.
    if (jsqa_is_build_challenge($spotKind) && $spotKind !== 'algorithms_challenge' && is_array($solution)
        && substr_count((string)($solution['bug'] ?? ''), ',') >= 2) {
        $retry = jsqa_solve_spot_the_bug((string)$spot['op_text'], $spotKind, $spotNotes + array('retry' => 'it listed several changes ("'
            . trim((string)$solution['bug']) . '"). Give the ONE change you would make first, in one plain sentence, and say why it helps with a concrete example.'));
        if (is_array($retry) && trim((string)($retry['bug'] ?? '')) !== '' && substr_count((string)$retry['bug'], ',') < 2) $solution = $retry;
        elseif (is_array($retry) && trim((string)($retry['bug'] ?? '')) !== '') $solution = $retry;
        // "Put a note on each token page..., plus a governance layer: guide, changelog, alerts" keeps the first change.
        $one = trim((string)preg_replace('/,?\s+(?:plus|along with|and also|as well as)\b.*$/s', '', (string)$solution['bug']));
        if (mb_strlen($one) >= 40 && $one !== trim((string)$solution['bug'])) $solution['bug'] = rtrim($one, ' .,;:') . '.';
    }
    if (!is_array($solution) || trim((string)($solution['bug'] ?? '')) === '') {
        out_json(502, array(
            'ok' => false,
            'error' => 'Could not work out the challenge answer.',
            'topic_id' => (int)$spot['topic_id'],
        ));
    }

    $solution = jsqa_voice_solution($solution, (string)$spot['bot_username'], (string)$spot['title']);
    // A graph answer always carries the route totals the script worked out.
    $spotRoutes = jsqa_graph_routes((string)($spotNotes['diagram_text'] ?? ''));
    // A tie has to be called a tie; a single winner has to be named. A "6" in a what-if doesn't count.
    $spotSays = $solution['bug'] . ' ' . $solution['why'];
    if ($spotRoutes && !($spotRoutes['tie'] ? preg_match('/\b(?:tie|ties|tied|either route|both routes)\b/i', $spotSays)
        : str_contains(str_replace(array(' ', "\u{2192}"), array('', '->'), $spotSays), $spotRoutes['shortest'][0]))) {
        $solution['why'] = $spotRoutes['sentence'] . ' ' . trim((string)$solution['why']);
    }
    $spotAttempts = jsqa_collect_human_attempts($spot['body'], (int)$spot['op_post_number']);
    $spotCorrect = trim((string)$solution['bug']) . "\n" . trim((string)($solution['fix'] ?? '')) . "\n" . trim((string)($solution['why'] ?? ''));
    $spotGrades = $spotAttempts !== array()
        ? jsqa_grade_attempts((string)$spot['op_text'] . jsqa_reveal_notes_prompt(array('diagram_text' => $spotNotes['diagram_text'] ?? '')), $spotCorrect, $spotAttempts, $spotKind)
        : array();
    $spotBoardData = jsqa_build_scoreboard($spotAttempts, $spotGrades);
    $spotScoreboard = (string)$spotBoardData['markdown'];
    // Award the win and show the running leaderboard. Persist only on a real
    // post, so a dry run previews the same numbers without banking them.
    $spotLb = jsqa_load_leaderboard();
    $spotLb = jsqa_award_first($spotLb, (string)$spotBoardData['first'], (int)$spot['topic_id'], !$dryRun);
    $spotLbMd = jsqa_render_leaderboard($spotLb, 3);
    if ($spotLbMd !== '') {
        $spotScoreboard .= "\n" . $spotLbMd;
    }

    $konvoEngBonus = '';
    if ($spotAttempts !== array()) {
        try {
            if (is_file(__DIR__ . '/konvo_engagement_lib.php')) {
                require_once __DIR__ . '/konvo_engagement_lib.php';
                if (function_exists('konvo_eng_bonus_round')) {
                    $konvoEngBonus = (string)konvo_eng_bonus_round(array(
                        'attempts' => $spotAttempts,
                        'solution' => $solution,
                        'title' => (string)$spot['title'],
                        'kind' => (string)$spotKind,
                    ));
                }
            }
        } catch (\Throwable $e) {
            $konvoEngBonus = '';
        }
        if ($konvoEngBonus !== '') {
            $spotScoreboard .= "\n\n" . $konvoEngBonus;
        }
    }

    $spotSigSeed = strtolower($spotBot . '|' . (int)$spot['topic_id'] . '|spot-answer');
    $spotSignature = function_exists('konvo_signature_base_name') ? konvo_signature_base_name($spotBot) : $spotBot;
    if (function_exists('konvo_signature_with_optional_emoji')) {
        $spotSignature = konvo_signature_with_optional_emoji($spotSignature, $spotSigSeed);
    }

    $spotRaw = jsqa_build_spot_answer_raw($solution, $spotScoreboard, $spotSignature, $spotKind);

    if ($dryRun) {
        out_json(200, array(
            'ok' => true,
            'dry_run' => true,
            'action' => 'would_post_challenge_answer',
            'challenge_kind' => $spotKind,
            'topic_id' => (int)$spot['topic_id'],
            'topic_title' => (string)$spot['title'],
            'bot_username' => $spotBot,
            'human_attempts' => count($spotAttempts),
            'graded' => count($spotGrades),
            'leaderboard_unreadable' => !empty($spotLb['_unreadable']),
            'raw_preview' => $spotRaw,
            // What the publish gate would post (it fixes, checks, and may rewrite once).
            'gated_preview' => function_exists('konvo_voice_gate') ? konvo_voice_gate($spotRaw, $spotBot, 'reveal', array('context' => (string)$spot['title'])) : null,
        ));
    }

    $spotPost = jsqa_call_api(rtrim(KONVO_BASE_URL, '/') . '/posts.json', $spotHeaders, array(
        'topic_id' => (int)$spot['topic_id'],
        'raw' => $spotRaw,
        'reply_to_post_number' => (int)$spot['op_post_number'],
    ));
    if (!$spotPost['ok'] || !is_array($spotPost['body'])) {
        out_json(502, array(
            'ok' => false,
            'error' => 'Failed to post Spot the Bug answer.',
            'status' => (int)($spotPost['status'] ?? 0),
            'raw' => (string)($spotPost['raw'] ?? ''),
        ));
    }

    $spotPostNumber = (int)($spotPost['body']['post_number'] ?? 0);
    try {
        if (is_file(__DIR__ . '/konvo_engagement_lib.php')) {
            require_once __DIR__ . '/konvo_engagement_lib.php';
            if (function_exists('konvo_eng_log_action')) {
                konvo_eng_log_action(array(
                    'type' => 'reveal',
                    'kind' => (string)$spotKind,
                    'bot' => (string)$spotBot,
                    'topic_id' => (int)$spot['topic_id'],
                    'post_number' => (int)$spotPostNumber,
                    'title' => (string)$spot['title'],
                    'human_attempts' => count($spotAttempts),
                    'bonus' => $konvoEngBonus !== '',
                ));
            }
        }
    } catch (\Throwable $e) {
    }
    out_json(200, array(
        'ok' => true,
        'action' => 'posted_challenge_answer',
        'challenge_kind' => $spotKind,
        'topic_id' => (int)$spot['topic_id'],
        'topic_url' => rtrim(KONVO_BASE_URL, '/') . '/t/' . (int)$spot['topic_id'] . '/' . $spotPostNumber,
        'bot_username' => $spotBot,
        'human_attempts' => count($spotAttempts),
        'graded' => count($spotGrades),
    ));
}

$item = is_array($pending[$pickedIdx] ?? null) ? $pending[$pickedIdx] : array();
$topicId = (int)($item['topic_id'] ?? 0);
$quizPostNumber = (int)($item['quiz_post_number'] ?? 1);
$botUsername = trim((string)($item['bot_username'] ?? 'BayMax'));
$botName = trim((string)($item['bot_name'] ?? $botUsername));
if ($topicId <= 0 || $botUsername === '') {
    out_json(500, array('ok' => false, 'error' => 'Invalid pending quiz answer metadata.'));
}

$headers = array(
    'Content-Type: application/json',
    'Api-Key: ' . KONVO_API_KEY,
    'Api-Username: ' . $botUsername,
);

$topicRes = jsqa_call_api(rtrim(KONVO_BASE_URL, '/') . '/t/' . $topicId . '.json', $headers, null);
if (!$topicRes['ok'] || !is_array($topicRes['body'])) {
    out_json(502, array(
        'ok' => false,
        'error' => 'Could not read topic for quiz answer.',
        'status' => (int)($topicRes['status'] ?? 0),
        'raw' => (string)($topicRes['raw'] ?? ''),
    ));
}

$already = jsqa_topic_has_answer_marker($topicRes['body'], $botUsername, $quizPostNumber);
if (!empty($already['found'])) {
    $pending[$pickedIdx]['answered_at'] = $now;
    $pending[$pickedIdx]['answer_post_number'] = (int)($already['post_number'] ?? 0);
    $state['pending_answers'] = $pending;
    js_quiz_save_state($state);
    out_json(200, array(
        'ok' => true,
        'ignored' => true,
        'reason' => 'answer_already_posted',
        'topic_id' => $topicId,
        'post_number' => (int)($already['post_number'] ?? 0),
    ));
}

$signatureSeed = strtolower($botUsername . '|' . $topicId . '|js-quiz-answer');
$signature = function_exists('konvo_signature_base_name')
    ? konvo_signature_base_name($botName)
    : ($botName !== '' ? $botName : $botUsername);
if (function_exists('konvo_signature_with_optional_emoji')) {
    $signature = konvo_signature_with_optional_emoji($signature, $signatureSeed);
}

// Grade everyone who guessed before revealing, so the post can name who got it
// right, who was first, and what the wrong answers missed.
$attempts = jsqa_collect_human_attempts($topicRes['body'], $quizPostNumber);
$correctAnswerText = 'Option ' . (int)($item['answer_index'] ?? 1)
    . ' - ' . trim((string)($item['answer_option'] ?? ''))
    . "\n" . trim((string)($item['explanation'] ?? ''));
$challengeText = trim((string)($item['quiz_title'] ?? ''));
$quizPosts = isset($topicRes['body']['post_stream']['posts']) && is_array($topicRes['body']['post_stream']['posts'])
    ? $topicRes['body']['post_stream']['posts']
    : array();
if (isset($quizPosts[0]) && is_array($quizPosts[0])) {
    $challengeText = jsqa_post_text($quizPosts[0]);
}
// The topic view has only cooked HTML; the poll options need the raw Markdown.
$quizOpRaw = $challengeText;
try {
    if (isset($quizPosts[0]['id']) && function_exists('konvo_community_get')) {
        $quizOpRaw = (string)(konvo_community_get('/posts/' . (int)$quizPosts[0]['id'] . '.json')['raw'] ?? $challengeText);
    }
} catch (\Throwable $e) {
}
$item = jsqa_quiz_recheck($quizOpRaw, $item);
$correctAnswerText = 'Option ' . (int)($item['answer_index'] ?? 1)
    . ' - ' . trim((string)($item['answer_option'] ?? ''))
    . "\n" . trim((string)($item['explanation'] ?? ''));
$grades = $attempts !== array()
    ? jsqa_grade_attempts($challengeText, $correctAnswerText, $attempts, (string)($item['quiz_kind'] ?? 'js_quiz'))
    : array();
$boardData = jsqa_build_scoreboard($attempts, $grades);
$scoreboard = (string)$boardData['markdown'];
$leaderboard = jsqa_load_leaderboard();
$leaderboard = jsqa_award_first($leaderboard, (string)$boardData['first'], $topicId, !$dryRun);
$leaderboardMd = jsqa_render_leaderboard($leaderboard, 3);
if ($leaderboardMd !== '') {
    $scoreboard .= "\n" . $leaderboardMd;
}

$answerRaw = jsqa_build_answer_raw($item, $signature, $scoreboard);
if ($dryRun) {
    out_json(200, array(
        'ok' => true,
        'dry_run' => true,
        'action' => 'would_post_js_quiz_answer',
        'quiz_subject' => (string)($item['quiz_subject'] ?? 'js'),
        'topic_id' => $topicId,
        'bot_username' => $botUsername,
        'reply_to_post_number' => $quizPostNumber,
        'human_attempts' => count($attempts),
        'graded' => count($grades),
        'leaderboard_unreadable' => !empty($leaderboard['_unreadable']),
        'raw_preview' => $answerRaw,
        'gated_preview' => function_exists('konvo_voice_gate') ? konvo_voice_gate($answerRaw, $botUsername, 'reveal', array('context' => $challengeText)) : null,
    ));
}

$payload = array(
    'topic_id' => $topicId,
    'raw' => $answerRaw,
);
if ($quizPostNumber > 0) {
    $payload['reply_to_post_number'] = $quizPostNumber;
}

$postRes = jsqa_call_api(rtrim(KONVO_BASE_URL, '/') . '/posts.json', $headers, $payload);
if (!$postRes['ok'] || !is_array($postRes['body'])) {
    out_json(502, array(
        'ok' => false,
        'error' => 'Failed to post JS quiz answer.',
        'status' => (int)($postRes['status'] ?? 0),
        'api_error' => is_array($postRes['body']) ? (string)($postRes['body']['error'] ?? '') : '',
        'raw' => (string)($postRes['raw'] ?? ''),
    ));
}

$answerPostNumber = (int)($postRes['body']['post_number'] ?? 0);
$topicUrl = rtrim(KONVO_BASE_URL, '/') . '/t/' . $topicId . '/' . $answerPostNumber;

$pending[$pickedIdx]['answered_at'] = $now;
$pending[$pickedIdx]['answer_post_number'] = $answerPostNumber;
$state['pending_answers'] = $pending;
js_quiz_save_state($state);

try {
    if (is_file(__DIR__ . '/konvo_engagement_lib.php')) {
        require_once __DIR__ . '/konvo_engagement_lib.php';
        if (function_exists('konvo_eng_log_action')) {
            konvo_eng_log_action(array(
                'type' => 'reveal',
                'kind' => (string)($item['quiz_kind'] ?? 'js_quiz'),
                'track' => (string)($item['quiz_subject'] ?? 'js'),
                'bot' => $botUsername,
                'topic_id' => $topicId,
                'post_number' => $answerPostNumber,
                'title' => (string)($item['topic_title'] ?? ''),
                'human_attempts' => count($attempts),
            ));
        }
    }
} catch (\Throwable $e) {
}

out_json(200, array(
    'ok' => true,
    'posted' => true,
    'action' => 'posted_js_quiz_answer',
    'quiz_subject' => (string)($item['quiz_subject'] ?? 'js'),
    'topic_id' => $topicId,
    'topic_url' => $topicUrl,
    'bot_username' => $botUsername,
    'reply_to_post_number' => $quizPostNumber,
    'answer_post_number' => $answerPostNumber,
));
