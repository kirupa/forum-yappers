<?php

/*
 * Browser-callable quiz poster (multiple choice, with a poll).
 *
 * Each run posts one quiz and rotates through the subjects in
 * KONVO_QUIZ_SUBJECTS (default "algorithms,design_systems"):
 * - algorithms: "Algorithms Quiz: Level: ..." in Programming (41)
 * - design_systems: "Design Systems Quiz: Level: ..." in Design (114)
 * - js: the original "JS Quiz: Level: ..." in Web Dev (42). It counts toward
 *   the one-JavaScript-topic-a-day cap (konvo_topic_mix_helper.php).
 *
 * Example:
 * https://www.kirupa.com/konvo_js_quiz_worker.php?key=YOUR_SECRET
 * https://www.kirupa.com/konvo_js_quiz_worker.php?key=YOUR_SECRET&dry_run=1
 * https://www.kirupa.com/konvo_js_quiz_worker.php?key=YOUR_SECRET&dry_run=1&subject=design_systems
 * https://www.kirupa.com/konvo_js_quiz_worker.php?key=YOUR_SECRET&force=1
 */

declare(strict_types=1);

require_once __DIR__ . '/konvo_anthropic_client.php';

header('Content-Type: application/json; charset=utf-8');

if (!function_exists('js_quiz_internal_error_out')) {
    function js_quiz_internal_error_out(string $message, int $status = 500): void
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
    js_quiz_internal_error_out('JS quiz worker exception: ' . $msg . ' [' . $where . ']', 500);
});

register_shutdown_function(static function (): void {
    $err = error_get_last();
    if (!is_array($err)) return;
    $type = (int)($err['type'] ?? 0);
    if (!in_array($type, array(E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR), true)) return;
    $msg = trim((string)($err['message'] ?? 'Fatal error'));
    $file = basename((string)($err['file'] ?? ''));
    $line = (int)($err['line'] ?? 0);
    js_quiz_internal_error_out('JS quiz worker fatal: ' . $msg . ' [' . $file . ':' . $line . ']', 500);
});

$signatureHelper = __DIR__ . '/konvo_signature_helper.php';
if (is_file($signatureHelper)) {
    require_once $signatureHelper;
}
$konvoModelRouter = __DIR__ . '/konvo_model_router.php';
if (is_file($konvoModelRouter)) {
    require_once $konvoModelRouter;
}
// Optional: draws the pictures that algorithms and design systems quizzes can carry.
if (is_file(__DIR__ . '/konvo_diagram_helper.php')) {
    require_once __DIR__ . '/konvo_diagram_helper.php';
}
$konvoTopicMixHelper = __DIR__ . '/konvo_topic_mix_helper.php';
if (is_file($konvoTopicMixHelper)) {
    try {
        require_once $konvoTopicMixHelper;
    } catch (\Throwable $e) {
        // Without the helper there is no daily JavaScript cap; quizzes post as before.
    }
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
if (!defined('KONVO_CATEGORY_ID')) define('KONVO_CATEGORY_ID', 42);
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

$quizzes = array(
    array(
        'title' => 'Microtasks vs timers output order',
        'difficulty' => 'Hard',
        'prompt' => 'What is the exact console output order?',
        'code' => "console.log('1');\nsetTimeout(() => console.log('2'), 0);\nPromise.resolve().then(() => console.log('3'));\nqueueMicrotask(() => console.log('4'));\nconsole.log('5');",
        'options' => array(
            '1, 5, 3, 4, 2',
            '1, 3, 4, 5, 2',
            '1, 5, 4, 3, 2',
            '1, 2, 5, 3, 4',
        ),
        'answer_index' => 1,
        'explanation' => 'Synchronous logs run first (`1`, then `5`). Microtasks from `Promise.then` and `queueMicrotask` run before timers, and they execute in queue order (`3`, then `4`). `setTimeout(..., 0)` runs afterward, so `2` is last.',
    ),
    array(
        'title' => 'Temporal dead zone edge case',
        'difficulty' => 'Medium',
        'prompt' => 'What happens when this runs?',
        'code' => "{\n  console.log(a);\n  let a = 10;\n}",
        'options' => array(
            'Logs undefined, then 10',
            'Logs null, then 10',
            'Throws ReferenceError before any log',
            'Throws SyntaxError at parse time',
        ),
        'answer_index' => 3,
        'explanation' => '`let a` is in the temporal dead zone from block start until its declaration line executes. Reading `a` before initialization throws a `ReferenceError`, so nothing is logged.',
    ),
    array(
        'title' => 'Method extraction and this binding',
        'difficulty' => 'Medium',
        'prompt' => 'What does this print?',
        'code' => "const obj = {\n  x: 41,\n  getX() { return this.x; }\n};\n\nconst fn = obj.getX;\nconsole.log(fn(), obj.getX.call({ x: 99 }));",
        'options' => array(
            '41 99',
            'undefined 99',
            '99 99',
            'TypeError is thrown',
        ),
        'answer_index' => 2,
        'explanation' => 'Extracting `obj.getX` into `fn` loses the object receiver. In this non-strict-style call, `fn()` reads `this.x` from the global object, which is typically `undefined`. The explicit `.call({ x: 99 })` binds `this`, so that part returns `99`.',
    ),
    array(
        'title' => 'Array map with implicit undefined',
        'difficulty' => 'Easy',
        'prompt' => 'What is the output?',
        'code' => "const out = [1, 2, 3].map((n) => {\n  if (n % 2) return;\n  return n * 2;\n});\n\nconsole.log(out.join(','));",
        'options' => array(
            ',4,',
            'undefined,4,undefined',
            '4',
            '2,4,6',
        ),
        'answer_index' => 1,
        'explanation' => 'For odd numbers, the callback returns `undefined`. So `out` becomes `[undefined, 4, undefined]`. `join(\',\')` turns `undefined` entries into empty strings, resulting in `,4,`.',
    ),
    array(
        'title' => 'Async return in finally',
        'difficulty' => 'Easy',
        'prompt' => 'What gets logged?',
        'code' => "async function f() {\n  try {\n    return 'A';\n  } finally {\n    return 'B';\n  }\n}\n\nf().then(console.log);",
        'options' => array(
            'A',
            'B',
            'A then B',
            'Unhandled promise rejection',
        ),
        'answer_index' => 2,
        'explanation' => 'A `return` in `finally` overrides a previous `return` from `try`. The promise resolves to `B`, so the log is just `B`.',
    ),
    array(
        'title' => 'Optional chaining with side effects',
        'difficulty' => 'Medium',
        'prompt' => 'What is printed by the final console.log?',
        'code' => "const x = {\n  value: 0,\n  inc() {\n    this.value++;\n    return this.value;\n  }\n};\n\nconst a = x.inc?.();\nconst b = (x.missing?.()) ?? 42;\nconsole.log(a, b, x.value);",
        'options' => array(
            '1 42 1',
            '1 undefined 1',
            'undefined 42 0',
            'TypeError is thrown',
        ),
        'answer_index' => 1,
        'explanation' => '`x.inc?.()` exists and runs, so `a` is `1` and `x.value` becomes `1`. `x.missing?.()` short-circuits to `undefined`, then nullish coalescing gives `42`. Final output is `1 42 1`.',
    ),
    array(
        'title' => 'Var vs let in timer loops',
        'difficulty' => 'Easy',
        'prompt' => 'What sequence is logged?',
        'code' => "for (var i = 0; i < 3; i++) {\n  setTimeout(() => console.log(i), 0);\n}\nfor (let j = 0; j < 3; j++) {\n  setTimeout(() => console.log(j), 0);\n}",
        'options' => array(
            '3 3 3 0 1 2',
            '0 1 2 0 1 2',
            '3 3 3 3 3 3',
            '0 1 2 3 3 3',
        ),
        'answer_index' => 1,
        'explanation' => '`var i` is function-scoped, so all first-loop callbacks share one binding and see `i === 3` when they run. `let j` is block-scoped per iteration, so the second-loop callbacks keep `0`, `1`, and `2`. Timers execute in scheduling order, so the three `3`s come first.',
    ),
);

$quizzes = array_merge($quizzes, array(
    array(
        'title' => 'Numeric sort comparator trap',
        'difficulty' => 'Easy',
        'theme' => 'arrays',
        'language' => 'js',
        'snippet_size' => 'tiny',
        'source_name' => 'MDN Array.sort',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Array/sort',
        'prompt' => 'What is logged?',
        'code' => "const nums = [10, 2, 1];\nnums.sort();\nconsole.log(nums.join(','));",
        'options' => array('1,2,10', '10,2,1', '1,10,2', '2,1,10'),
        'answer_index' => 3,
        'explanation' => 'Without a comparator, sort converts values to strings and compares lexicographically.',
    ),
    array(
        'title' => 'Object key coercion collision',
        'difficulty' => 'Medium',
        'theme' => 'objects',
        'language' => 'js',
        'snippet_size' => 'short',
        'source_name' => 'MDN Property accessors',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Operators/Property_accessors',
        'prompt' => 'What does this print?',
        'code' => "const a = {};\nconst b = {};\nconst obj = {};\nobj[a] = 'first';\nobj[b] = 'second';\nconsole.log(Object.keys(obj).length, obj[a]);",
        'options' => array('2 first', '2 second', '1 first', '1 second'),
        'answer_index' => 4,
        'explanation' => 'Object keys are strings here, so both object keys coerce to \"[object Object]\" and collide.',
    ),
    array(
        'title' => 'Sparse array mapping holes',
        'difficulty' => 'Medium',
        'theme' => 'arrays',
        'language' => 'js',
        'snippet_size' => 'short',
        'source_name' => 'MDN Array.map',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Array/map',
        'prompt' => 'What is the final output?',
        'code' => "const a = new Array(3);\nconst b = a.map(() => 1);\nconsole.log(a.length, b.length, 0 in b, b.join('-'));",
        'options' => array('3 3 true 1-1-1', '3 3 false --', '0 0 false ', '3 0 false '),
        'answer_index' => 2,
        'explanation' => 'Holes remain holes through map callbacks, so indices are still empty slots.',
    ),
    array(
        'title' => 'Destructuring defaults and null',
        'difficulty' => 'Easy',
        'theme' => 'syntax',
        'language' => 'js',
        'snippet_size' => 'tiny',
        'source_name' => 'MDN Destructuring',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Operators/Destructuring',
        'prompt' => 'What gets logged?',
        'code' => "const { x = 5 } = { x: null };\nconsole.log(x);",
        'options' => array('5', 'null', 'undefined', 'TypeError'),
        'answer_index' => 2,
        'explanation' => 'Destructuring defaults apply only when the value is undefined, not null.',
    ),
    array(
        'title' => 'Regex global test state leak',
        'difficulty' => 'Hard',
        'theme' => 'regex',
        'language' => 'js',
        'snippet_size' => 'short',
        'source_name' => 'MDN RegExp.test',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/RegExp/test',
        'prompt' => 'What is printed?',
        'code' => "const re = /a/g;\nconsole.log(re.test('a'), re.test('a'), re.test('a'));\nconsole.log(re.lastIndex);",
        'options' => array('true true true / 0', 'true false true / 1', 'true false true / 0', 'true false false / 0'),
        'answer_index' => 3,
        'explanation' => 'Global regex advances lastIndex across calls and resets when a test fails at end of input.',
    ),
    array(
        'title' => 'Shared reference mutation surprise',
        'difficulty' => 'Easy',
        'theme' => 'immutability',
        'language' => 'js',
        'snippet_size' => 'short',
        'source_name' => 'kirupa Objects and References',
        'source_url' => 'https://www.kirupa.com/html5/working_with_objects_in_javascript.htm',
        'prompt' => 'What does this log?',
        'code' => "const base = { count: 0 };\nconst arr = Array(3).fill(base);\narr[1].count = 7;\nconsole.log(arr[0].count, arr[2].count);",
        'options' => array('0 0', '7 0', '0 7', '7 7'),
        'answer_index' => 4,
        'explanation' => 'Array.fill with an object repeats the same reference for every slot.',
    ),
    array(
        'title' => 'Set identity with object literals',
        'difficulty' => 'Medium',
        'theme' => 'collections',
        'language' => 'js',
        'snippet_size' => 'tiny',
        'source_name' => 'MDN Set',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Set',
        'prompt' => 'What is the output?',
        'code' => "const s = new Set();\ns.add({ id: 1 });\ns.add({ id: 1 });\nconsole.log(s.size);",
        'options' => array('1', '2', '0', 'TypeError'),
        'answer_index' => 2,
        'explanation' => 'Objects are unique by reference, so two separate literals count as different entries.',
    ),
    array(
        'title' => 'Fetch error handling misconception',
        'difficulty' => 'Hard',
        'theme' => 'network',
        'language' => 'js',
        'snippet_size' => 'medium',
        'source_name' => 'MDN Fetch API',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/API/Fetch_API/Using_Fetch',
        'prompt' => 'Which branch runs when the server returns 404?',
        'code' => "fetch('/missing')\n  .then((r) => {\n    if (!r.ok) return 'bad';\n    return 'good';\n  })\n  .catch(() => 'caught')\n  .then((v) => console.log(v));",
        'options' => array('good', 'bad', 'caught', 'nothing, promise rejects silently'),
        'answer_index' => 2,
        'explanation' => 'fetch resolves for HTTP errors; catch is for network failures or thrown errors.',
    ),
    array(
        'title' => 'Prototype method and detached call',
        'difficulty' => 'Hard',
        'theme' => 'prototypes',
        'language' => 'js',
        'snippet_size' => 'medium',
        'source_name' => 'MDN this',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Operators/this',
        'prompt' => 'What is logged in strict mode?',
        'code' => "\"use strict\";\nclass Counter {\n  constructor() { this.n = 1; }\n  inc() { this.n += 1; return this.n; }\n}\nconst c = new Counter();\nconst fn = c.inc;\ntry {\n  console.log(fn());\n} catch (e) {\n  console.log(e.name);\n}",
        'options' => array('2', 'NaN', 'TypeError', 'ReferenceError'),
        'answer_index' => 3,
        'explanation' => 'Detached method call has undefined this in strict mode, so accessing this.n throws.',
    ),
    array(
        'title' => 'Node list snapshot vs live collection',
        'difficulty' => 'Hard',
        'theme' => 'dom',
        'language' => 'js',
        'snippet_size' => 'long',
        'source_name' => 'MDN querySelectorAll',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/API/Document/querySelectorAll',
        'prompt' => 'Assuming this runs in a browser, what logs?',
        'code' => "const ul = document.createElement('ul');\nul.innerHTML = '<li>A</li><li>B</li>';\ndocument.body.appendChild(ul);\n\nconst staticList = ul.querySelectorAll('li');\nconst liveList = ul.getElementsByTagName('li');\n\nconst li = document.createElement('li');\nli.textContent = 'C';\nul.appendChild(li);\n\nconsole.log(staticList.length, liveList.length);",
        'options' => array('2 2', '3 3', '2 3', '3 2'),
        'answer_index' => 3,
        'explanation' => 'querySelectorAll gives a static snapshot, while getElementsByTagName is live.',
    ),
    array(
        'title' => 'Reduce accumulator initialization edge case',
        'difficulty' => 'Medium',
        'theme' => 'arrays',
        'language' => 'js',
        'snippet_size' => 'short',
        'source_name' => 'MDN Array.reduce',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Array/reduce',
        'prompt' => 'What happens here?',
        'code' => "const arr = [];\nconst total = arr.reduce((sum, n) => sum + n);\nconsole.log(total);",
        'options' => array('0', 'undefined', 'NaN', 'TypeError'),
        'answer_index' => 4,
        'explanation' => 'reduce on an empty array without an initial value throws TypeError.',
    ),
    array(
        'title' => 'Map key identity with NaN',
        'difficulty' => 'Extremely Easy',
        'theme' => 'collections',
        'language' => 'js',
        'snippet_size' => 'tiny',
        'source_name' => 'MDN Map',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Map',
        'prompt' => 'What is printed?',
        'code' => "const m = new Map();\nm.set(NaN, 'first');\nm.set(NaN, 'second');\nconsole.log(m.size, m.get(NaN));",
        'options' => array('2 first', '2 second', '1 second', '1 first'),
        'answer_index' => 3,
        'explanation' => 'Map treats NaN keys as the same key for equality.',
    ),
    array(
        'title' => 'Generator consumption order puzzle',
        'difficulty' => 'Extremely Hard',
        'theme' => 'iterators',
        'language' => 'js',
        'snippet_size' => 'long',
        'source_name' => 'MDN Generators',
        'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Generator',
        'prompt' => 'What is logged?',
        'code' => "function* g() {\n  yield 1;\n  yield 2;\n  return 3;\n}\nconst it = g();\nconst a = [...it];\nconst b = it.next();\nconsole.log(a.join(','), b.value, b.done);",
        'options' => array('1,2,3 3 true', '1,2 undefined true', '1,2 3 false', '1,2 undefined false'),
        'answer_index' => 2,
        'explanation' => 'Spread consumes yielded values only and exhausts the iterator; next then returns done true with undefined value.',
    ),
));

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

function js_quiz_llm_json(array $payload): array
{
    return konvo_anthropic_chat_json($payload, 70);
}

function js_quiz_extract_json_object(string $content): ?array
{
    $content = trim($content);
    if ($content === '') return null;

    $decoded = json_decode($content, true);
    if (is_array($decoded)) return $decoded;

    $start = strpos($content, '{');
    $end = strrpos($content, '}');
    if ($start === false || $end === false || $end <= $start) return null;
    $slice = substr($content, (int)$start, (int)($end - $start + 1));
    $decoded = json_decode((string)$slice, true);
    return is_array($decoded) ? $decoded : null;
}

function js_quiz_norm_lang(string $lang): string
{
    $v = strtolower(trim($lang));
    if ($v === 'js' || $v === 'javascript' || $v === 'node') return 'js';
    if ($v === 'ts' || $v === 'typescript') return 'ts';
    if ($v === 'html') return 'html';
    if ($v === 'css') return 'css';
    return 'js';
}

// ------------------------------------------------------------------ subjects

function js_quiz_env_int(string $name, int $default): int
{
    $v = trim((string)getenv($name));
    return ($v !== '' && ctype_digit($v) && (int)$v > 0) ? (int)$v : $default;
}

function js_quiz_norm_subject(string $s): string
{
    $s = str_replace(array('-', ' '), '_', strtolower(trim($s)));
    if (in_array($s, array('algorithms', 'algorithm', 'algo', 'algos', 'dsa', 'data_structures'), true)) return 'algorithms';
    if (in_array($s, array('design_systems', 'design_system', 'designsystems', 'ds'), true)) return 'design_systems';
    if (in_array($s, array('js', 'javascript'), true)) return 'js';
    return '';
}

function js_quiz_subject_meta(string $subject): array
{
    switch ($subject) {
        case 'algorithms':
            return array(
                'subject' => 'algorithms',
                'label' => 'Algorithms Quiz',
                'kind' => 'algorithms_quiz',
                'category_id' => js_quiz_env_int('KONVO_ALGORITHMS_CATEGORY_ID', 41),
                'bots' => array('BayMax', 'MechaPrime', 'quelly', 'ellen1979', 'sarah_connor', 'hariseldon', 'vaultboy', 'wafflefries', 'yoshiii'),
            );
        case 'design_systems':
            return array(
                'subject' => 'design_systems',
                'label' => 'Design Systems Quiz',
                'kind' => 'design_systems_quiz',
                'category_id' => js_quiz_env_int('KONVO_DESIGN_SYSTEMS_CATEGORY_ID', 114),
                'bots' => array('yoshiii', 'bobamilk', 'sora', 'arthurdent', 'quelly', 'wafflefries', 'BayMax'),
            );
        default:
            return array(
                'subject' => 'js',
                'label' => 'JS Quiz',
                'kind' => 'js_quiz',
                'category_id' => (int)KONVO_CATEGORY_ID,
                'bots' => array(),
            );
    }
}

/** Subjects to rotate through, from KONVO_QUIZ_SUBJECTS. */
function js_quiz_enabled_subjects(): array
{
    $env = trim((string)getenv('KONVO_QUIZ_SUBJECTS'));
    $list = array();
    foreach (explode(',', $env !== '' ? $env : 'algorithms,design_systems') as $part) {
        $s = js_quiz_norm_subject($part);
        if ($s !== '' && !in_array($s, $list, true)) $list[] = $s;
    }
    return $list !== array() ? $list : array('algorithms', 'design_systems');
}

/** The subject after the one posted last time. */
function js_quiz_pick_subject(array $state, array $enabled): string
{
    if ($enabled === array()) return 'algorithms';
    $last = js_quiz_norm_subject((string)($state['last_subject'] ?? ''));
    $i = array_search($last, $enabled, true);
    if ($i === false) return $enabled[0];
    return $enabled[((int)$i + 1) % count($enabled)];
}

function js_quiz_subject_of(array $quiz): string
{
    $s = js_quiz_norm_subject((string)($quiz['_subject'] ?? ''));
    return $s !== '' ? $s : 'js';
}

function js_quiz_pick_bot_for_subject($bots, string $subject)
{
    $want = array_map('strtolower', js_quiz_subject_meta($subject)['bots']);
    if ($want !== array() && is_array($bots)) {
        $matched = array();
        foreach ($bots as $b) {
            if (is_array($b) && in_array(strtolower((string)($b['username'] ?? '')), $want, true)) $matched[] = $b;
        }
        if ($matched !== array()) return $matched[mt_rand(0, count($matched) - 1)];
    }
    return js_quiz_pick_bot($bots);
}

/** Code languages a non-JavaScript quiz may use. Anything else reads as plain text. */
function js_quiz_norm_subject_lang(string $lang, string $subject): string
{
    if ($subject === 'js') return js_quiz_norm_lang($lang);
    $v = strtolower(trim($lang));
    $aliases = array('py' => 'python', 'python3' => 'python', 'pseudo' => 'pseudocode', 'plain' => 'text', 'plaintext' => 'text', 'txt' => 'text', 'scss' => 'css');
    if (isset($aliases[$v])) $v = $aliases[$v];
    $allowed = $subject === 'algorithms' ? array('python', 'pseudocode', 'text') : array('css', 'json', 'html', 'text');
    return in_array($v, $allowed, true) ? $v : 'text';
}

/** Prose that is about JavaScript. "No JavaScript" and "without React" do not count. */
function js_quiz_text_is_js(string $text): bool
{
    $names = '(?:javascript|js|jsx|tsx|typescript|ts|ecmascript|node(?:\.?js)?|npm|jquery|scripting|scripts?|frameworks?|libraries|react|vue|svelte|angular)';
    $t = preg_replace('/\b(?:no|not|without|never|avoid)\s+(?:any\s+|using\s+)?' . $names . '(?:\s*(?:,|or|and|\/)\s*(?:no\s+)?' . $names . ')*\b/i', ' ', $text) ?? $text;
    if (function_exists('konvo_mix_text_mentions_js')) {
        if (konvo_mix_text_mentions_js($t)) return true;
    } elseif (preg_match('/\b(?:javascript|typescript|node\.?js|jquery)\b/i', $t) || preg_match('/\b(?:JS|JSX|React|Vue|Svelte|Angular)\b/', $t)) {
        return true;
    }
    return function_exists('konvo_mix_code_looks_js') && konvo_mix_code_looks_js($t);
}

/** Whether a quiz item is JavaScript content (language, snippet, or wording). */
function js_quiz_is_js_content(array $q): bool
{
    $lang = strtolower(trim((string)($q['language'] ?? '')));
    if (function_exists('konvo_mix_is_js_lang') ? konvo_mix_is_js_lang($lang) : in_array($lang, array('js', 'javascript', 'ts', 'typescript', 'jsx', 'tsx'), true)) {
        return true;
    }
    $code = (string)($q['code'] ?? '');
    if (trim($code) !== '' && function_exists('konvo_mix_code_looks_js') && konvo_mix_code_looks_js($code)) return true;
    $opts = isset($q['options']) && is_array($q['options']) ? implode("\n", array_map('strval', $q['options'])) : '';
    return js_quiz_text_is_js((string)($q['title'] ?? '') . "\n" . (string)($q['prompt'] ?? '') . "\n" . $opts . "\n" . (string)($q['explanation'] ?? ''));
}

/** Move the correct option to a random slot, so the answer is not always A or B. */
function js_quiz_shuffle_options(array $quiz): array
{
    $opts = isset($quiz['options']) && is_array($quiz['options']) ? array_values($quiz['options']) : array();
    $ai = (int)($quiz['answer_index'] ?? 0);
    if (count($opts) !== 4 || $ai < 1 || $ai > 4) return $quiz;
    $correct = $opts[$ai - 1];
    $order = array(0, 1, 2, 3);
    shuffle($order);
    $shuffled = array();
    foreach ($order as $i) $shuffled[] = $opts[$i];
    $pos = array_search($correct, $shuffled, true);
    if ($pos === false) return $quiz;
    $quiz['options'] = $shuffled;
    $quiz['answer_index'] = (int)$pos + 1;
    return $quiz;
}

/** Loads the engagement library once. False when it is missing or broken; quizzes still post. */
function js_quiz_eng_ready(): bool
{
    static $ready = null;
    if ($ready !== null) return $ready;
    $ready = false;
    try {
        $p = __DIR__ . '/konvo_engagement_lib.php';
        if (is_file($p)) {
            require_once $p;
            $ready = function_exists('konvo_eng_log_action');
        }
    } catch (\Throwable $e) {
        $ready = false;
    }
    return $ready;
}

function js_quiz_eng_count(string $key): void
{
    if (!js_quiz_eng_ready() || !function_exists('konvo_eng_count')) return;
    try {
        konvo_eng_count($key);
    } catch (\Throwable $e) {
    }
}

/**
 * Hand-checked quizzes for when the model call fails. answer_index is 1-based.
 * None of them is JavaScript, and options never refer to each other, so they
 * can be shuffled.
 */
function js_quiz_subject_fallbacks(string $subject): array
{
    $dsa = 'https://www.kirupa.com/data_structures_algorithms/';
    if ($subject === 'algorithms') {
        $items = array(
            array(
                'title' => 'Lookup In A Sorted List',
                'difficulty' => 'Easy',
                'theme' => 'binary search',
                'source_name' => 'kirupa Binary Search',
                'source_url' => $dsa . 'binary_search.htm',
                'prompt' => 'A sorted list holds 1,000,000 user IDs. With binary search, about how many comparisons does it take, at most, to find an ID or learn that it is missing?',
                'code' => '',
                'options' => array('About 20', 'About 1,000', 'About 500,000', 'About 1,000,000'),
                'answer_index' => 1,
                'explanation' => 'Binary search halves what is left on every comparison, so it needs about log2(1,000,000) steps, which is roughly 20. About 500,000 is the average for a linear scan, the tempting answer if you picture checking IDs one by one.',
            ),
            array(
                'title' => 'Breadth First Visit Order',
                'difficulty' => 'Medium',
                'theme' => 'graph traversal',
                'source_name' => 'kirupa DFS and BFS',
                'source_url' => $dsa . 'dfs_bfs.htm',
                'prompt' => 'Breadth-first search starts at A, follows the arrows, and checks each node\'s neighbors in alphabetical order. In what order does it visit the nodes?',
                'code' => '',
                'diagram' => array('type' => 'graph', 'shape' => 'circle', 'directed' => true, 'caption' => 'Start at A and follow the arrows',
                    'alt' => 'A directed graph: A points to B and C, B points to D, C points to D and E, and D points to F.',
                    'nodes' => array(
                        array('id' => 'A', 'label' => 'A', 'row' => 1, 'col' => 0),
                        array('id' => 'B', 'label' => 'B', 'row' => 0, 'col' => 1),
                        array('id' => 'C', 'label' => 'C', 'row' => 2, 'col' => 1),
                        array('id' => 'D', 'label' => 'D', 'row' => 1, 'col' => 2),
                        array('id' => 'E', 'label' => 'E', 'row' => 2, 'col' => 3),
                        array('id' => 'F', 'label' => 'F', 'row' => 1, 'col' => 3),
                    ),
                    'edges' => array(
                        array('from' => 'A', 'to' => 'B'), array('from' => 'A', 'to' => 'C'), array('from' => 'B', 'to' => 'D'),
                        array('from' => 'C', 'to' => 'D'), array('from' => 'C', 'to' => 'E'), array('from' => 'D', 'to' => 'F'),
                    )),
                'options' => array('A, B, C, D, E, F', 'A, B, D, F, C, E', 'A, C, E, D, F, B', 'A, B, C, E, D, F'),
                'answer_index' => 1,
                'explanation' => 'BFS works from a queue, so it finishes a whole level before going deeper: A, then its neighbors B and C, then D and E, then F. A, B, D, F, C, E is the depth-first order, the trap if you picture following one path to the end before backing up.',
            ),
            array(
                'title' => 'Fastest Duplicate Check',
                'difficulty' => 'Easy',
                'theme' => 'hash tables',
                'source_name' => 'kirupa Hashtables',
                'source_url' => $dsa . 'hashtable_hashmap_dictionary.htm',
                'prompt' => 'You need to know whether a list of n numbers has any duplicates. Which approach has the best expected running time?',
                'code' => '',
                'options' => array(
                    'Add each number to a hash set and stop at the first repeat',
                    'Sort the list, then compare neighbors',
                    'Compare every pair of numbers',
                    'Binary search for each number in the unsorted list',
                ),
                'answer_index' => 1,
                'explanation' => 'A hash set has expected O(1) inserts and lookups, so one pass is O(n) on average. Sorting first works and uses less extra memory, but it costs O(n log n). Comparing every pair is O(n^2), and binary search needs a sorted list to begin with.',
            ),
            array(
                'title' => 'Stable Sort Tie Order',
                'difficulty' => 'Medium',
                'theme' => 'sorting stability',
                'source_name' => 'kirupa Stability in Sorting Algorithms',
                'source_url' => $dsa . 'stability_sorting_algorithms.htm',
                'prompt' => 'These records are already in name order. You sort them by grade, A before B, with a stable sort. What order do the names come out in?',
                'language' => 'python',
                'code' => "students = [\n    (\"Ana\", \"B\"),\n    (\"Ben\", \"A\"),\n    (\"Cy\", \"B\"),\n    (\"Dee\", \"A\"),\n]",
                'options' => array('Ben, Dee, Ana, Cy', 'Dee, Ben, Ana, Cy', 'Ben, Dee, Cy, Ana', 'Ana, Cy, Ben, Dee'),
                'answer_index' => 1,
                'explanation' => 'A stable sort keeps records with equal keys in their original order. Ben was ahead of Dee and Ana was ahead of Cy, so you get Ben, Dee, then Ana, Cy. An unstable sort may swap either pair, which is why stability matters when you sort by one field and then another.',
            ),
            array(
                'title' => 'Memoized Fibonacci Calls',
                'difficulty' => 'Hard',
                'theme' => 'recursion and memoization',
                'source_name' => 'kirupa Fibonacci and Going Beyond Recursion',
                'source_url' => $dsa . 'fibonacci_going_beyond_recursion.htm',
                'prompt' => 'With this cache in place, how many times does fib run in total when you call fib(6)?',
                'language' => 'python',
                'code' => "cache = {}\n\ndef fib(n):\n    if n < 2:\n        return n\n    if n in cache:\n        return cache[n]\n    cache[n] = fib(n - 1) + fib(n - 2)\n    return cache[n]",
                'options' => array('11', '7', '25', '6'),
                'answer_index' => 1,
                'explanation' => 'fib(6) down to fib(2) each get computed once, and each of those makes two calls, so the total is 2n - 1 = 11. Most of those calls return straight from the cache. 25 is the count without the cache, and 7 counts only the distinct values of n.',
            ),
        );
    } elseif ($subject === 'design_systems') {
        $items = array(
            array(
                'title' => 'Tokens For A Rebrand',
                'difficulty' => 'Easy',
                'theme' => 'design tokens',
                'source_name' => 'W3C Design Tokens Format',
                'source_url' => 'https://tr.designtokens.org/format/',
                'prompt' => 'Every button uses a token named blue-500 for its background. The brand color is about to change to green. Which setup makes that change the easiest?',
                'code' => '',
                'options' => array(
                    'Buttons use a semantic token like color-action-primary that points at blue-500',
                    'Keep the blue-500 name and change its value to green',
                    'Find and replace blue-500 with green-500 in every component',
                    'Give each button its own hard-coded hex value',
                ),
                'answer_index' => 1,
                'explanation' => 'A semantic token names the job, not the value, so a rebrand only changes what that one token points to. Changing blue-500 to green makes the name lie to everyone who reads it, and find and replace touches every component and misses the ones you forget.',
            ),
            array(
                'title' => 'Contrast For Body Text',
                'difficulty' => 'Easy',
                'theme' => 'color contrast',
                'source_name' => 'WCAG 2.2 Contrast (Minimum)',
                'source_url' => 'https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html',
                'prompt' => 'Your body copy is #999 gray on a white background, about 2.8:1 contrast. What does WCAG 2.2 level AA require before it passes?',
                'code' => '',
                'options' => array(
                    'At least 4.5:1 for regular-size text',
                    'At least 3:1, the same as icons and borders',
                    'At least 7:1 for any text',
                    'Nothing, as long as the font is 16px or larger',
                ),
                'answer_index' => 1,
                'explanation' => 'AA asks for 4.5:1 on regular-size text. 3:1 only applies to large text (about 24px, or about 19px bold) and to UI parts like icons and borders, which is why it is the tempting pick. 7:1 is the stricter AAA level, and 16px is not large enough for the 3:1 exception.',
            ),
            array(
                'title' => 'Breaking Change Version Bump',
                'difficulty' => 'Medium',
                'theme' => 'versioning and deprecation',
                'source_name' => 'Semantic Versioning',
                'source_url' => 'https://semver.org/',
                'prompt' => "Your design system is on 3.4.2. The next release renames the button's kind option to variant and removes kind completely. Under semantic versioning, what is the next version number?",
                'code' => '',
                'options' => array('4.0.0', '3.5.0', '3.4.3', '3.5.0, with a changelog note'),
                'answer_index' => 1,
                'explanation' => 'Removing kind breaks every product still using it, and semver saves breaking changes for a major release, so 3.4.2 goes to 4.0.0. The friendlier path is to add variant in 3.5.0 while kind still works with a deprecation warning, then remove kind in 4.0.0.',
            ),
            array(
                'title' => 'Dark Mode Token Layer',
                'difficulty' => 'Medium',
                'theme' => 'semantic tokens and theming',
                'source_name' => 'MDN CSS custom properties',
                'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/CSS/Using_CSS_custom_properties',
                'prompt' => 'You are adding a dark theme. Which tokens should get new values in dark mode?',
                'language' => 'css',
                'code' => ":root {\n  --gray-900: #111111;\n  --gray-50: #fafafa;\n  --color-text: var(--gray-900);\n  --color-surface: var(--gray-50);\n}",
                'options' => array(
                    'The semantic ones, --color-text and --color-surface',
                    'The primitive ones, --gray-900 and --gray-50',
                    'None of them; each component defines its own dark colors',
                    'All four, so every value in the palette flips',
                ),
                'answer_index' => 1,
                'explanation' => 'Primitives describe the palette, so --gray-900 should stay the same dark gray in every theme. Semantic tokens describe roles, so in dark mode --color-text points at a light gray and --color-surface at a dark one. Flipping primitives makes the names lie, and per-component colors drift apart fast.',
            ),
            array(
                'title' => 'Variant Or Boolean Options',
                'difficulty' => 'Hard',
                'theme' => 'component api design',
                'source_name' => 'GOV.UK Design System',
                'source_url' => 'https://design-system.service.gov.uk/',
                'prompt' => 'A button component has three on/off options: primary, danger, and ghost. Teams keep shipping buttons with primary and danger both on, a combination nobody designed. What fixes the root cause?',
                'code' => '',
                'options' => array(
                    'Replace the three options with one variant option that takes a single value',
                    'Document that primary and danger should never be combined',
                    'Add a lint warning when two of the options are on',
                    'Let whichever option is set last win',
                ),
                'answer_index' => 1,
                'explanation' => 'Three independent on/off options allow eight combinations, and most of them were never designed. One variant option with values like primary, danger, and ghost makes the bad states impossible to express. Docs and lint rules help, but they only catch the mistake after someone makes it.',
            ),
        );
    } else {
        return array();
    }
    foreach ($items as $i => $item) {
        $items[$i]['_subject'] = $subject;
        if (!isset($items[$i]['language'])) $items[$i]['language'] = '';
    }
    return $items;
}

function js_quiz_recent_vals(array $state, string $key, int $max = 12): array
{
    $out = array();
    if (isset($state[$key]) && is_array($state[$key])) {
        foreach ($state[$key] as $v) {
            $s = strtolower(trim((string)$v));
            if ($s === '') continue;
            if (!in_array($s, $out, true)) $out[] = $s;
            if (count($out) >= $max) break;
        }
    }
    return $out;
}

function js_quiz_source_seeds(string $subject = 'js'): array
{
    if ($subject === 'algorithms') {
        $dsa = 'https://www.kirupa.com/data_structures_algorithms/';
        return array(
            array('theme' => 'big-o', 'source_name' => 'kirupa Big-O Notation', 'source_url' => $dsa . 'big_o_notation.htm'),
            array('theme' => 'binary search', 'source_name' => 'kirupa Binary Search', 'source_url' => $dsa . 'binary_search.htm'),
            array('theme' => 'hash tables', 'source_name' => 'kirupa Hashtables', 'source_url' => $dsa . 'hashtable_hashmap_dictionary.htm'),
            array('theme' => 'heaps', 'source_name' => 'kirupa Heaps', 'source_url' => $dsa . 'heap.htm'),
            array('theme' => 'graph traversal', 'source_name' => 'kirupa DFS and BFS', 'source_url' => $dsa . 'dfs_bfs.htm'),
            array('theme' => 'shortest paths', 'source_name' => 'kirupa Dijkstra', 'source_url' => $dsa . 'dijkstra_shortest_path.htm'),
            array('theme' => 'binary search trees', 'source_name' => 'kirupa Binary Search Tree', 'source_url' => $dsa . 'binary_search_tree.htm'),
            array('theme' => 'tree traversal', 'source_name' => 'kirupa Binary Tree Traversal', 'source_url' => $dsa . 'binary_tree_traversal.htm'),
            array('theme' => 'tries', 'source_name' => 'kirupa Tries', 'source_url' => $dsa . 'tries_prefix_tree.htm'),
            array('theme' => 'bloom filters', 'source_name' => 'kirupa Bloom Filter', 'source_url' => $dsa . 'bloom_filter.htm'),
            array('theme' => 'sorting stability', 'source_name' => 'kirupa Stability in Sorting', 'source_url' => $dsa . 'stability_sorting_algorithms.htm'),
            array('theme' => 'counting and radix sort', 'source_name' => 'kirupa Radix Sort', 'source_url' => $dsa . 'radix_sort.htm'),
            array('theme' => 'recursion and memoization', 'source_name' => 'kirupa Fibonacci and Recursion', 'source_url' => $dsa . 'fibonacci_going_beyond_recursion.htm'),
            array('theme' => 'linked lists', 'source_name' => 'kirupa Linked List', 'source_url' => $dsa . 'linked_list.htm'),
            array('theme' => 'graphs', 'source_name' => 'kirupa Graphs', 'source_url' => $dsa . 'graphs.htm'),
        );
    }
    if ($subject === 'design_systems') {
        return array(
            array('theme' => 'design tokens', 'source_name' => 'W3C Design Tokens Format', 'source_url' => 'https://tr.designtokens.org/format/'),
            array('theme' => 'semantic tokens and theming', 'source_name' => 'Material Design 3 tokens', 'source_url' => 'https://m3.material.io/foundations/design-tokens/overview'),
            array('theme' => 'color contrast', 'source_name' => 'WCAG 2.2 Contrast (Minimum)', 'source_url' => 'https://www.w3.org/WAI/WCAG22/Understanding/contrast-minimum.html'),
            array('theme' => 'focus states', 'source_name' => 'WCAG 2.2 Focus Visible', 'source_url' => 'https://www.w3.org/WAI/WCAG22/Understanding/focus-visible.html'),
            array('theme' => 'target size', 'source_name' => 'WCAG 2.2 Target Size (Minimum)', 'source_url' => 'https://www.w3.org/WAI/WCAG22/Understanding/target-size-minimum.html'),
            array('theme' => 'component api design', 'source_name' => 'GOV.UK Design System', 'source_url' => 'https://design-system.service.gov.uk/'),
            array('theme' => 'atomic design', 'source_name' => 'Atomic Design', 'source_url' => 'https://atomicdesign.bradfrost.com/'),
            array('theme' => 'versioning and deprecation', 'source_name' => 'Semantic Versioning', 'source_url' => 'https://semver.org/'),
            array('theme' => 'css custom properties', 'source_name' => 'MDN CSS custom properties', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/CSS/Using_CSS_custom_properties'),
            array('theme' => 'dark mode', 'source_name' => 'MDN prefers-color-scheme', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/CSS/@media/prefers-color-scheme'),
            array('theme' => 'motion', 'source_name' => 'MDN prefers-reduced-motion', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/CSS/@media/prefers-reduced-motion'),
            array('theme' => 'governance and contribution', 'source_name' => 'Carbon Design System', 'source_url' => 'https://carbondesignsystem.com/'),
            array('theme' => 'spacing and type scales', 'source_name' => 'GOV.UK Design System styles', 'source_url' => 'https://design-system.service.gov.uk/styles/'),
            array('theme' => 'documentation and adoption', 'source_name' => 'GOV.UK Design System', 'source_url' => 'https://design-system.service.gov.uk/'),
        );
    }
    return array(
        array('theme' => 'arrays', 'source_name' => 'MDN Array docs', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Array'),
        array('theme' => 'objects', 'source_name' => 'MDN Object docs', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Object'),
        array('theme' => 'dom', 'source_name' => 'MDN DOM API', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/API/Document_Object_Model'),
        array('theme' => 'regex', 'source_name' => 'MDN RegExp', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Guide/Regular_expressions'),
        array('theme' => 'iterators', 'source_name' => 'MDN Iteration protocols', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Iteration_protocols'),
        array('theme' => 'network', 'source_name' => 'MDN Fetch API', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/API/Fetch_API'),
        array('theme' => 'immutability', 'source_name' => 'kirupa JavaScript Objects', 'source_url' => 'https://www.kirupa.com/html5/working_with_objects_in_javascript.htm'),
        array('theme' => 'scope', 'source_name' => 'kirupa JS Scope', 'source_url' => 'https://www.kirupa.com/html5/understanding_javascript_scope.htm'),
        array('theme' => 'events', 'source_name' => 'kirupa Event Handling', 'source_url' => 'https://www.kirupa.com/html5/introduction_to_javascript_events.htm'),
        array('theme' => 'canvas', 'source_name' => 'kirupa Canvas Basics', 'source_url' => 'https://www.kirupa.com/html5/getting_started_with_canvas.htm'),
        array('theme' => 'collections', 'source_name' => 'MDN Map and Set', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/Map'),
        array('theme' => 'strings', 'source_name' => 'MDN String docs', 'source_url' => 'https://developer.mozilla.org/en-US/docs/Web/JavaScript/Reference/Global_Objects/String'),
    );
}

function js_quiz_pick_seed(array $state, string $subject = 'js'): array
{
    $seeds = js_quiz_source_seeds($subject);
    $recentThemes = js_quiz_recent_vals($state, 'recent_themes', 8);
    $pool = array();
    foreach ($seeds as $s) {
        $k = strtolower(trim((string)($s['theme'] ?? '')));
        if ($k !== '' && !in_array($k, $recentThemes, true)) $pool[] = $s;
    }
    if ($pool === array()) $pool = $seeds;
    return $pool[mt_rand(0, count($pool) - 1)];
}

function js_quiz_pick_target_difficulty(array $state): string
{
    $recent = js_quiz_recent_vals($state, 'recent_difficulties', 5);
    $choices = array('Extremely Easy', 'Easy', 'Medium', 'Hard', 'Extremely Hard');
    $pool = array();
    foreach ($choices as $d) {
        if (!in_array(strtolower($d), $recent, true)) $pool[] = $d;
    }
    if ($pool === array()) $pool = $choices;
    return $pool[mt_rand(0, count($pool) - 1)];
}

function js_quiz_pick_target_size(array $state): string
{
    $recent = js_quiz_recent_vals($state, 'recent_sizes', 5);
    $choices = array('tiny', 'short', 'medium', 'long');
    $pool = array();
    foreach ($choices as $v) {
        if (!in_array(strtolower($v), $recent, true)) $pool[] = $v;
    }
    if ($pool === array()) $pool = $choices;
    return $pool[mt_rand(0, count($pool) - 1)];
}

function js_quiz_validate_generated(array $q, string $subject = 'js'): bool
{
    $title = trim((string)($q['title'] ?? ''));
    $prompt = trim((string)($q['prompt'] ?? ''));
    $code = rtrim((string)($q['code'] ?? ''));
    $opts = isset($q['options']) && is_array($q['options']) ? array_values($q['options']) : array();
    $ai = (int)($q['answer_index'] ?? 0);
    $exp = trim((string)($q['explanation'] ?? ''));
    // Only the JavaScript quiz is built around a snippet; the others may skip code.
    if ($title === '' || $prompt === '' || $exp === '') return false;
    if ($subject === 'js' && $code === '') return false;
    if (count($opts) !== 4) return false;
    $seen = array();
    foreach ($opts as $o) {
        if (!is_scalar($o) || trim((string)$o) === '') return false;
        // Discourse rejects a poll with repeated options.
        $k = strtolower(trim((string)$o));
        if (isset($seen[$k])) return false;
        $seen[$k] = true;
    }
    if ($ai < 1 || $ai > 4) return false;
    if ($subject !== 'js' && js_quiz_is_js_content($q)) return false;
    // Quizzes ask people to read and reason, never to write code.
    if (function_exists('konvo_text_asks_for_code') && konvo_text_asks_for_code($prompt) !== '') return false;
    $diagram = $q['diagram'] ?? null;
    if (is_array($diagram) && !in_array(strtolower(trim((string)($diagram['type'] ?? 'none'))), array('', 'none'), true)
        && (!function_exists('konvo_diagram_clean') || konvo_diagram_clean($diagram) === null)) return false;
    return true;
}

function js_quiz_diagram_prompt(array $types): string
{
    return function_exists('konvo_diagram_prompt') ? konvo_diagram_prompt($types) : 'diagram: always {"type":"none"}.';
}

/** System and user prompts for the non-JavaScript subjects. */
function js_quiz_subject_prompts(string $subject, array $ctx): array
{
    $shared = "Use this source as conceptual inspiration: {$ctx['source_name']} ({$ctx['source_url']}). Do not copy text verbatim.\n"
        . "Primary theme: {$ctx['theme']}\n"
        . "Target difficulty: {$ctx['difficulty']}\n"
        . "Target snippet size if you include code: {$ctx['size']}\n"
        . "Recent titles to avoid: {$ctx['avoid_titles']}\n"
        . "Recent themes to avoid: {$ctx['avoid_themes']}\n\n"
        . "Hard requirements:\n"
        . "- Return JSON with keys: title, difficulty, theme, source_name, source_url, language, snippet_size, prompt, code, diagram, options, answer_index, explanation.\n"
        . "- The question is about reading and reasoning. Never ask people to write, implement, or paste code.\n";
    $common = "- options must be exactly 4 distinct, plausible plain-text choices, each under 90 characters, with no markdown. Options must not refer to each other (no \"all of the above\" or \"both A and B\").\n"
        . "- answer_index must be 1..4, and exactly one option is correct.\n"
        . "- prompt is one or two short sentences. A concrete mini-scenario beats a definition.\n"
        . "- title is 2 to 6 words, with no prefix like \"Quiz:\".\n"
        . "- explanation is 2 to 4 sentences: why the answer is right, and why the most tempting wrong option is wrong.\n"
        . "- Never write JavaScript, TypeScript, or JSX, and do not mention JavaScript, TypeScript, Node, React, Vue, Angular, Svelte, or any other JS framework anywhere.\n"
        . "- Do not use em dashes.\n"
        . "- No markdown fences, JSON only.";

    if ($subject === 'design_systems') {
        $system = 'You write multiple-choice design systems quiz items for a friendly forum of designers and front-end developers. Return strict JSON only.';
        $user = "Generate one design systems quiz item.\n"
            . $shared
            . "- Ground it in a situation a design system team really faces: naming or layering tokens, theming and dark mode, accessibility (contrast, focus, target size, motion), component API choices, variants, documentation, versioning and deprecation, contribution and governance, or adoption.\n"
            . "- There must be one defensible best answer. The other three should be tempting but clearly weaker once explained.\n"
            . "- code is optional. Leave it as an empty string unless a short CSS custom property block, JSON token file, or HTML snippet (under 12 lines) makes the question clearer. No script tags or inline event handlers.\n"
            . "- language must be one of: css, json, html, text, or an empty string when code is empty.\n"
            . "- " . js_quiz_diagram_prompt(array('swatches', 'graph', 'tree', 'array')) . "\n"
            . $common;
        return array($system, $user);
    }

    $system = 'You write multiple-choice algorithms and data structures quiz items for a friendly developer forum. Return strict JSON only.';
    $user = "Generate one algorithms quiz item.\n"
        . $shared
        . "- Test reasoning, not trivia: running time, picking the right data structure, tracing a few steps of an algorithm on a small input, or the edge case that breaks an approach.\n"
        . "- code is optional. Leave it as an empty string when the question reads better without code. If you include code, keep it under 12 lines of Python or Python-style pseudocode.\n"
        . "- language must be one of: python, pseudocode, text, or an empty string when code is empty.\n"
        . "- A picture often beats code here: a small tree, graph, array, or grid that the question is about. Use a diagram or code, rarely both.\n"
        . "- " . js_quiz_diagram_prompt(array('tree', 'graph', 'array', 'grid')) . "\n"
        . "- Double-check the answer by working it through step by step before you return it.\n"
        . $common;
    return array($system, $user);
}

/**
 * Solve the generated quiz a second time, without seeing the intended answer, and keep
 * it only when both agree. Quiz 684267 shipped "two O(n) passes is O(n^2)" as correct.
 * A checker that is unavailable does not block the quiz.
 */
function js_quiz_answer_agrees(array $quiz): bool
{
    $options = array_values((array)($quiz['options'] ?? array()));
    $want = (int)($quiz['answer_index'] ?? 0);
    if (count($options) < 2 || $want < 1 || $want > count($options)) return false;
    $list = '';
    foreach ($options as $i => $o) $list .= ($i + 1) . '. ' . preg_replace('/^\s*[A-D][.)]\s*/', '', (string)$o) . "\n";
    $res = js_quiz_llm_json(array(
        'model' => konvo_runtime_writer_model(),
        'max_tokens' => 2048,
        'reasoning_effort' => 'low',
        'messages' => array(
            array('role' => 'system', 'content' => 'Answer a multiple-choice quiz carefully. Return ONLY JSON: {"answer": <option number>}.'),
            array('role' => 'user', 'content' => trim((string)($quiz['title'] ?? '')) . "\n" . trim((string)($quiz['prompt'] ?? ''))
                . (trim((string)($quiz['code'] ?? '')) !== '' ? "\n\n" . (string)$quiz['code'] : '') . "\n\nOptions:\n" . $list),
        ),
    ));
    if (empty($res['ok'])) return true;
    $obj = js_quiz_extract_json_object(trim((string)($res['body']['choices'][0]['message']['content'] ?? '')));
    if (!is_array($obj) || !isset($obj['answer'])) return true;
    return (int)$obj['answer'] === $want;
}

function js_quiz_generate_with_llm(array $state, string $subject = 'js'): array
{
    if (KONVO_ANTHROPIC_API_KEY === '') {
        return array('ok' => false, 'error' => 'ANTHROPIC_API_KEY missing');
    }

    $seed = js_quiz_pick_seed($state, $subject);
    $targetDifficulty = js_quiz_pick_target_difficulty($state);
    $targetSize = js_quiz_pick_target_size($state);
    $recentTitles = js_quiz_recent_vals($state, 'recent_titles', 16);
    $recentThemes = js_quiz_recent_vals($state, 'recent_themes', 12);

    $avoidTitles = $recentTitles === array() ? '(none)' : implode('; ', $recentTitles);
    $avoidThemes = $recentThemes === array() ? '(none)' : implode(', ', $recentThemes);
    $sourceName = (string)($seed['source_name'] ?? 'MDN');
    $sourceUrl = (string)($seed['source_url'] ?? 'https://developer.mozilla.org/');
    $theme = (string)($seed['theme'] ?? 'javascript');

    if ($subject !== 'js') {
        list($system, $user) = js_quiz_subject_prompts($subject, array(
            'source_name' => $sourceName,
            'source_url' => $sourceUrl,
            'theme' => $theme,
            'difficulty' => $targetDifficulty,
            'size' => $targetSize,
            'avoid_titles' => $avoidTitles,
            'avoid_themes' => $avoidThemes,
        ));
        $error = 'quiz generation failed';
        // One retry when the first answer is unusable, unless the first call was slow.
        for ($attempt = 1; $attempt <= 2; $attempt++) {
            $started = microtime(true);
            $res = js_quiz_llm_json(array(
                'model' => konvo_model_for_task('deep_question', array('technical' => true)),
                'temperature' => 0.9,
                'max_tokens' => 1200,
                'messages' => array(
                    array('role' => 'system', 'content' => $system),
                    array('role' => 'user', 'content' => $user),
                ),
            ));
            if (!$res['ok']) {
                return $res;
            }
            $obj = js_quiz_extract_json_object(trim((string)($res['body']['choices'][0]['message']['content'] ?? '')));
            if (!is_array($obj)) {
                $error = 'quiz response format error';
            } else {
                $obj['code'] = rtrim((string)($obj['code'] ?? ''));
                // A model that fences its code anyway would get a second fence in the post.
                $obj['code'] = rtrim((string)preg_replace(array('/^\s*```[\w-]*[ \t]*\R/', '/\R?```\s*$/'), '', $obj['code']));
                // Check the language the model declared before it is normalized away.
                if (js_quiz_validate_generated($obj, $subject) && js_quiz_answer_agrees($obj)) {
                    $obj['_subject'] = $subject;
                    $obj['language'] = $obj['code'] === '' ? '' : js_quiz_norm_subject_lang((string)($obj['language'] ?? ''), $subject);
                    $obj['difficulty'] = trim((string)($obj['difficulty'] ?? $targetDifficulty));
                    $obj['theme'] = trim((string)($obj['theme'] ?? $theme));
                    $obj['source_name'] = trim((string)($obj['source_name'] ?? $sourceName));
                    $obj['source_url'] = trim((string)($obj['source_url'] ?? $sourceUrl));
                    $obj['snippet_size'] = $obj['code'] === '' ? 'none' : strtolower(trim((string)($obj['snippet_size'] ?? $targetSize)));
                    $obj['options'] = array_map(static function ($o): string {
                        return trim((string)$o);
                    }, array_values($obj['options']));
                    return array('ok' => true, 'quiz' => $obj, 'attempts' => $attempt);
                }
                $error = js_quiz_is_js_content($obj) ? 'quiz mentioned JavaScript' : 'quiz validation failed';
            }
            if ((microtime(true) - $started) > 45) {
                break;
            }
        }
        return array('ok' => false, 'error' => $error);
    }

    $system = 'You generate JavaScript quiz items for a forum. Return strict JSON only.';
    $user = "Generate one JS quiz item.\n"
        . "Use this source as conceptual inspiration: {$sourceName} ({$sourceUrl}). Do not copy text verbatim.\n"
        . "Primary theme: {$theme}\n"
        . "Target difficulty: {$targetDifficulty}\n"
        . "Target snippet size: {$targetSize}\n"
        . "Recent titles to avoid: {$avoidTitles}\n"
        . "Recent themes to avoid: {$avoidThemes}\n\n"
        . "Hard requirements:\n"
        . "- Return JSON with keys: title, difficulty, theme, source_name, source_url, language, snippet_size, prompt, code, options, answer_index, explanation.\n"
        . "- language must be one of: js, ts, html, css.\n"
        . "- options must be exactly 4 plausible choices.\n"
        . "- answer_index must be 1..4.\n"
        . "- prompt must be short and clear.\n"
        . "- no timer/async/debounce topics unless absolutely necessary; prefer broad variety.\n"
        . "- code should be practical and self-contained.\n"
        . "- no markdown fences, JSON only.";

    $payload = array(
        'model' => konvo_model_for_task('deep_question', array('technical' => true)),
        'temperature' => 0.95,
        'max_tokens' => 1200,
        'messages' => array(
            array('role' => 'system', 'content' => $system),
            array('role' => 'user', 'content' => $user),
        ),
    );
    $res = js_quiz_llm_json($payload);
    if (!$res['ok']) return $res;

    $content = trim((string)($res['body']['choices'][0]['message']['content'] ?? ''));
    $obj = js_quiz_extract_json_object($content);
    if (!is_array($obj)) {
        return array('ok' => false, 'error' => 'OpenAI response format error');
    }

    $obj['difficulty'] = trim((string)($obj['difficulty'] ?? $targetDifficulty));
    $obj['theme'] = trim((string)($obj['theme'] ?? $theme));
    $obj['source_name'] = trim((string)($obj['source_name'] ?? $sourceName));
    $obj['source_url'] = trim((string)($obj['source_url'] ?? $sourceUrl));
    $obj['snippet_size'] = strtolower(trim((string)($obj['snippet_size'] ?? $targetSize)));
    $obj['language'] = js_quiz_norm_lang((string)($obj['language'] ?? 'js'));
    if (!js_quiz_validate_generated($obj)) {
        return array('ok' => false, 'error' => 'OpenAI quiz validation failed');
    }
    if (!js_quiz_answer_agrees($obj)) {
        return array('ok' => false, 'error' => 'quiz answer failed an independent check');
    }
    return array('ok' => true, 'quiz' => $obj);
}

function js_quiz_enrich_quiz(array $quiz): array
{
    $subject = js_quiz_subject_of($quiz);
    if ($subject !== 'js') {
        $quiz['_subject'] = $subject;
        $quiz['code'] = rtrim((string)($quiz['code'] ?? ''));
        $quiz['language'] = $quiz['code'] === '' ? '' : js_quiz_norm_subject_lang((string)($quiz['language'] ?? ''), $subject);
        if (!isset($quiz['theme']) || trim((string)$quiz['theme']) === '') {
            $quiz['theme'] = $subject === 'algorithms' ? 'algorithms' : 'design systems';
        }
        if ($quiz['code'] === '') {
            $quiz['snippet_size'] = 'none';
        } elseif (!isset($quiz['snippet_size']) || trim((string)$quiz['snippet_size']) === '' || strtolower(trim((string)$quiz['snippet_size'])) === 'none') {
            $lines = substr_count($quiz['code'], "\n") + 1;
            $quiz['snippet_size'] = $lines <= 4 ? 'tiny' : ($lines <= 8 ? 'short' : ($lines <= 15 ? 'medium' : 'long'));
        }
        if (!isset($quiz['source_name'])) $quiz['source_name'] = '';
        if (!isset($quiz['source_url'])) $quiz['source_url'] = '';
        return $quiz;
    }
    if (!isset($quiz['language']) || trim((string)$quiz['language']) === '') $quiz['language'] = 'js';
    $quiz['language'] = js_quiz_norm_lang((string)$quiz['language']);
    if (!isset($quiz['theme']) || trim((string)$quiz['theme']) === '') {
        $blob = strtolower((string)($quiz['title'] ?? '') . "\n" . (string)($quiz['prompt'] ?? '') . "\n" . (string)($quiz['code'] ?? ''));
        if (preg_match('/\b(dom|document|queryselector|element|classlist)\b/', $blob)) $quiz['theme'] = 'dom';
        elseif (preg_match('/\b(regex|regexp)\b/', $blob)) $quiz['theme'] = 'regex';
        elseif (preg_match('/\b(map|set|weakmap|weakset)\b/', $blob)) $quiz['theme'] = 'collections';
        elseif (preg_match('/\b(fetch|request|response|http)\b/', $blob)) $quiz['theme'] = 'network';
        elseif (preg_match('/\b(array|reduce|filter|map\(|sort\(|find\()\b/', $blob)) $quiz['theme'] = 'arrays';
        elseif (preg_match('/\b(object|prototype|this|class)\b/', $blob)) $quiz['theme'] = 'objects';
        else $quiz['theme'] = 'javascript';
    }
    if (!isset($quiz['snippet_size']) || trim((string)$quiz['snippet_size']) === '') {
        $lines = substr_count((string)($quiz['code'] ?? ''), "\n") + 1;
        if ($lines <= 4) $quiz['snippet_size'] = 'tiny';
        elseif ($lines <= 8) $quiz['snippet_size'] = 'short';
        elseif ($lines <= 15) $quiz['snippet_size'] = 'medium';
        else $quiz['snippet_size'] = 'long';
    }
    if (!isset($quiz['source_name'])) $quiz['source_name'] = '';
    if (!isset($quiz['source_url'])) $quiz['source_url'] = '';
    return $quiz;
}

function js_quiz_pick_bot($bots)
{
    if (!is_array($bots) || count($bots) === 0) {
        return array('username' => 'BayMax', 'name' => 'BayMax');
    }
    shuffle($bots);
    return $bots[0];
}

function js_quiz_pick_quiz($quizzes, $state, string $subject = 'js')
{
    $generated = js_quiz_generate_with_llm(is_array($state) ? $state : array(), $subject);
    if (!empty($generated['ok']) && isset($generated['quiz']) && is_array($generated['quiz'])) {
        $q = js_quiz_enrich_quiz($generated['quiz']);
        $q['_origin'] = 'llm';
        return $subject === 'js' ? $q : js_quiz_shuffle_options($q);
    }
    if ($subject !== 'js') {
        // The JavaScript pool never stands in for another subject.
        $quizzes = js_quiz_subject_fallbacks($subject);
    }

    if (!is_array($quizzes) || count($quizzes) === 0) {
        $fallback = array(
            'title' => 'Closure and event loop output',
            'difficulty' => 'Medium',
            'prompt' => 'What is the output?',
            'code' => "console.log('fallback');",
            'options' => array('fallback', 'undefined', 'null', 'TypeError'),
            'answer_index' => 1,
            'explanation' => 'Only one statement runs, so the console prints fallback.',
        );
        $fallback = js_quiz_enrich_quiz($fallback);
        $fallback['_origin'] = 'fallback';
        return $fallback;
    }

    $recent = array();
    if (is_array($state) && isset($state['recent_titles']) && is_array($state['recent_titles'])) {
        foreach ($state['recent_titles'] as $t) {
            $k = strtolower(trim((string)$t));
            if ($k !== '') $recent[$k] = true;
        }
    }

    $pool = array();
    foreach ($quizzes as $q) {
        $k = strtolower(trim((string)($q['title'] ?? '')));
        if ($k === '' || isset($recent[$k])) continue;
        $pool[] = $q;
    }
    if ($pool === array()) {
        $pool = $quizzes;
    }

    $recentThemes = js_quiz_recent_vals(is_array($state) ? $state : array(), 'recent_themes', 8);
    $recentDiff = js_quiz_recent_vals(is_array($state) ? $state : array(), 'recent_difficulties', 4);
    $filtered = array();
    foreach ($pool as $q) {
        $qq = js_quiz_enrich_quiz(is_array($q) ? $q : array());
        $runtimeBlob = strtolower((string)($qq['title'] ?? '') . "\n" . (string)($qq['prompt'] ?? '') . "\n" . (string)($qq['code'] ?? ''));
        $isRuntimeHeavy = (bool)preg_match('/\b(settimeout|setinterval|debounce|throttle|queuemicrotask|microtask|promise|async|await)\b/', $runtimeBlob);
        if ($isRuntimeHeavy && mt_rand(1, 100) <= 88) {
            continue;
        }
        $theme = strtolower(trim((string)($qq['theme'] ?? '')));
        $diff = strtolower(trim((string)($qq['difficulty'] ?? '')));
        if ($theme !== '' && in_array($theme, $recentThemes, true) && mt_rand(1, 100) <= 75) {
            continue;
        }
        if ($diff !== '' && in_array($diff, $recentDiff, true) && mt_rand(1, 100) <= 60) {
            continue;
        }
        $filtered[] = $qq;
    }
    if ($filtered === array()) {
        $filtered = array_map('js_quiz_enrich_quiz', $pool);
    }
    $targetDifficulty = js_quiz_pick_target_difficulty(is_array($state) ? $state : array());
    $targetDifficultyNorm = js_quiz_normalize_difficulty($targetDifficulty);
    if ($targetDifficultyNorm === '') $targetDifficultyNorm = 'Medium';
    $targetSize = js_quiz_pick_target_size(is_array($state) ? $state : array());

    $focused = array();
    foreach ($filtered as $qq) {
        $qqDiffNorm = js_quiz_normalize_difficulty((string)($qq['difficulty'] ?? ''));
        $qqSize = strtolower(trim((string)($qq['snippet_size'] ?? '')));
        if ($qqDiffNorm === $targetDifficultyNorm && $qqSize === $targetSize) {
            $focused[] = $qq;
        }
    }
    if ($focused === array()) {
        foreach ($filtered as $qq) {
            $qqDiffNorm = js_quiz_normalize_difficulty((string)($qq['difficulty'] ?? ''));
            if ($qqDiffNorm === $targetDifficultyNorm) $focused[] = $qq;
        }
    }
    if ($focused === array()) {
        foreach ($filtered as $qq) {
            $qqSize = strtolower(trim((string)($qq['snippet_size'] ?? '')));
            if ($qqSize === $targetSize) $focused[] = $qq;
        }
    }
    if ($focused === array()) $focused = $filtered;

    $picked = $focused[mt_rand(0, count($focused) - 1)];
    $picked['_origin'] = 'curated';
    $picked['_target_difficulty'] = $targetDifficulty;
    $picked['_target_size'] = $targetSize;
    $picked['_llm_error'] = (string)($generated['error'] ?? '');
    return $subject === 'js' ? $picked : js_quiz_shuffle_options($picked);
}

function js_quiz_normalize_difficulty($difficulty)
{
    $d = strtolower(trim((string)$difficulty));
    if ($d === 'easy' || $d === 'beginner' || $d === 'basic' || $d === 'extremely easy' || $d === 'very easy') return 'Easy';
    if ($d === 'medium' || $d === 'intermediate' || $d === 'mid') return 'Medium';
    if ($d === 'hard' || $d === 'advanced' || $d === 'expert' || $d === 'extremely hard' || $d === 'very hard') return 'Hard';
    return '';
}

function js_quiz_infer_difficulty($quiz)
{
    $explicit = js_quiz_normalize_difficulty((string)($quiz['difficulty'] ?? ''));
    if ($explicit !== '') return $explicit;

    $code = strtolower((string)($quiz['code'] ?? ''));
    $prompt = strtolower((string)($quiz['prompt'] ?? ''));
    $score = 0;

    if (preg_match('/\b(async|await|promise|queuemicrotask|microtask|finally)\b/', $code)) $score += 2;
    if (preg_match('/\b(this|call\(|bind\(|prototype)\b/', $code)) $score += 1;
    if (preg_match('/\?\?|\?\./', $code)) $score += 1;
    if (preg_match('/\b(let|const|var)\b/', $code) && preg_match('/for\s*\(/', $code)) $score += 1;
    if (substr_count($code, "\n") >= 8) $score += 1;
    if (preg_match('/\bexact|sequence|order\b/', $prompt)) $score += 1;

    if ($score <= 1) return 'Easy';
    if ($score <= 3) return 'Medium';
    return 'Hard';
}

function js_quiz_title($title, $difficulty = '', $label = 'JS Quiz')
{
    $label = trim((string)$label) !== '' ? trim((string)$label) : 'JS Quiz';
    $default = $label === 'JS Quiz' ? 'Output challenge' : 'Quick check';
    $t = trim((string)$title);
    if ($t === '') $t = $default;
    $t = preg_replace('/^\s*(?:JS|Algorithms?|Design\s+Systems?)\s*Quiz\s*:\s*/i', '', $t) ?? $t;
    $t = preg_replace('/^\s*(Easy|Medium|Hard)\s*:\s*/i', '', $t) ?? $t;
    $t = trim((string)$t);
    if ($t === '') $t = $default;

    $level = js_quiz_normalize_difficulty($difficulty);
    if ($level === '') $level = 'Medium';
    return $label . ': ' . $level . ': ' . $t;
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

function js_quiz_build_raw($quiz, $signature)
{
    $subject = js_quiz_subject_of(is_array($quiz) ? $quiz : array());
    $prompt = trim((string)($quiz['prompt'] ?? 'What is the correct output?'));
    if ($prompt === '') $prompt = $subject === 'js' ? 'What is the correct output?' : 'Which option is correct?';
    $code = rtrim((string)($quiz['code'] ?? ''));
    if ($subject === 'js') {
        if ($code === '') $code = "console.log('hello');";
        $lang = js_quiz_norm_lang((string)($quiz['language'] ?? 'js'));
    } else {
        $lang = js_quiz_norm_subject_lang((string)($quiz['language'] ?? ''), $subject);
        if ($lang === 'pseudocode') $lang = 'text';
    }
    $options = isset($quiz['options']) && is_array($quiz['options']) ? $quiz['options'] : array();

    if (count($options) < 4) {
        $options = array('Option 1', 'Option 2', 'Option 3', 'Option 4');
    }
    $options = array_slice(array_values($options), 0, 4);

    $lines = array();
    $lines[] = $prompt;
    $lines[] = '';
    $diagramMd = trim((string)($quiz['_diagram_md'] ?? ''));
    if ($diagramMd !== '') {
        $lines[] = $diagramMd;
        $lines[] = '';
    }
    if ($code !== '') {
        $lines[] = '```' . $lang;
        $lines[] = $code;
        $lines[] = '```';
        $lines[] = '';
    }
    $lines[] = '[poll type=regular results=always public=true chartType=bar]';
    foreach ($options as $opt) {
        $lines[] = '* ' . trim((string)$opt);
    }
    $lines[] = '[/poll]';
    if ($subject !== 'js') {
        $lines[] = '';
        $lines[] = 'Vote, then reply with how you reasoned it out. The answer goes up in about a day.';
    }

    return normalize_signature_once(implode("\n", $lines), $signature);
}

function js_quiz_pending_item($quiz, $bot, $topicId, $quizPostNumber, $topicTitle)
{
    $options = isset($quiz['options']) && is_array($quiz['options']) ? array_values($quiz['options']) : array();
    if (count($options) < 4) {
        $options = array('Option 1', 'Option 2', 'Option 3', 'Option 4');
    }
    $options = array_slice($options, 0, 4);

    $answerIndex = (int)($quiz['answer_index'] ?? 1);
    if ($answerIndex < 1 || $answerIndex > count($options)) {
        $answerIndex = 1;
    }
    $answerOption = trim((string)($options[$answerIndex - 1] ?? $options[0]));
    $subject = js_quiz_subject_of(is_array($quiz) ? $quiz : array());
    $meta = js_quiz_subject_meta($subject);
    $explanation = trim((string)($quiz['explanation'] ?? ''));
    if ($explanation === '') {
        $explanation = $subject === 'js'
            ? 'The correct option follows JavaScript execution order and scope rules in this snippet.'
            : 'The correct option is the one that holds up once you work through the scenario step by step.';
    }

    $now = time();
    return array(
        'id' => 'jsquiz_' . $topicId . '_' . $quizPostNumber . '_' . $now,
        'topic_id' => (int)$topicId,
        'quiz_post_number' => (int)$quizPostNumber,
        'topic_title' => (string)$topicTitle,
        'quiz_title' => (string)($quiz['title'] ?? ''),
        'quiz_subject' => $subject,
        'quiz_kind' => (string)$meta['kind'],
        'quiz_label' => (string)$meta['label'],
        'quiz_difficulty' => js_quiz_infer_difficulty($quiz),
        'quiz_theme' => (string)($quiz['theme'] ?? ''),
        'quiz_source_name' => (string)($quiz['source_name'] ?? ''),
        'quiz_source_url' => (string)($quiz['source_url'] ?? ''),
        'quiz_snippet_size' => (string)($quiz['snippet_size'] ?? ''),
        'bot_username' => (string)($bot['username'] ?? 'BayMax'),
        'bot_name' => (string)($bot['name'] ?? 'BayMax'),
        'answer_index' => $answerIndex,
        'answer_option' => $answerOption,
        'explanation' => $explanation,
        'created_at' => $now,
        'due_at' => $now + (24 * 60 * 60),
        'answered_at' => 0,
        'answer_post_number' => 0,
    );
}

function js_quiz_post_topic($botUsername, $title, $raw, int $categoryId = 0)
{
    $webdev = (int)KONVO_CATEGORY_ID;
    $categoryId = $categoryId > 0 ? $categoryId : $webdev;
    $res = js_quiz_post_topic_once($botUsername, $title, $raw, $categoryId);
    // If the subject's category refuses the topic, Web Dev still gets the quiz.
    if (!$res['ok'] && $categoryId !== $webdev && in_array((int)$res['status'], array(403, 404, 422), true)) {
        $retry = js_quiz_post_topic_once($botUsername, $title, $raw, $webdev);
        $retry['category_fallback_from'] = $categoryId;
        $retry['first_status'] = (int)$res['status'];
        return $retry;
    }
    return $res;
}

function js_quiz_post_topic_once($botUsername, $title, $raw, int $categoryId)
{
    return konvo_community_write(rtrim(KONVO_BASE_URL, '/') . '/posts.json', [
        'Content-Type: application/json', 'Api-Key: ' . KONVO_API_KEY, 'Api-Username: ' . $botUsername,
    ], ['title' => (string)$title, 'raw' => (string)$raw, 'category' => (int)$categoryId]) + ['category_id' => $categoryId];
}

function jsq_call_api(string $url, array $headers, ?array $payload = null): array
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

function jsq_poll_text_norm($text): string
{
    $text = html_entity_decode((string)$text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    $text = trim(strip_tags((string)$text));
    $text = preg_replace('/\s+/', ' ', (string)$text);
    return trim((string)$text);
}

function jsq_resolve_poll_vote_target(array $topicBody, int $topicPostId, int $answerIndex, string $answerOption): array
{
    $posts = isset($topicBody['post_stream']['posts']) && is_array($topicBody['post_stream']['posts'])
        ? $topicBody['post_stream']['posts']
        : array();
    if ($posts === array()) {
        return array('ok' => false, 'error' => 'No posts found in topic body.');
    }

    $targetPost = null;
    foreach ($posts as $p) {
        if (!is_array($p)) continue;
        if ((int)($p['id'] ?? 0) === $topicPostId) {
            $targetPost = $p;
            break;
        }
    }
    if (!is_array($targetPost) && is_array($posts[0] ?? null)) {
        $targetPost = $posts[0];
    }
    if (!is_array($targetPost)) {
        return array('ok' => false, 'error' => 'Could not locate target quiz post.');
    }

    $polls = isset($targetPost['polls']) && is_array($targetPost['polls']) ? $targetPost['polls'] : array();
    if ($polls === array() || !is_array($polls[0] ?? null)) {
        return array('ok' => false, 'error' => 'No poll found on quiz post.');
    }
    $poll = $polls[0];
    $pollName = trim((string)($poll['name'] ?? 'poll'));
    if ($pollName === '') $pollName = 'poll';

    $options = isset($poll['options']) && is_array($poll['options']) ? array_values($poll['options']) : array();
    if ($options === array()) {
        return array('ok' => false, 'error' => 'Poll options missing.');
    }

    $desiredNorm = jsq_poll_text_norm($answerOption);
    $pickedOptionId = '';
    foreach ($options as $idx => $opt) {
        if (!is_array($opt)) continue;
        $optId = trim((string)($opt['id'] ?? ''));
        $optHtml = jsq_poll_text_norm((string)($opt['html'] ?? ''));
        if ($optId === '') continue;
        if ($desiredNorm !== '' && strcasecmp($desiredNorm, $optHtml) === 0) {
            $pickedOptionId = $optId;
            break;
        }
        if ($pickedOptionId === '' && (int)$idx === max(0, $answerIndex - 1)) {
            $pickedOptionId = $optId;
        }
    }

    if ($pickedOptionId === '') {
        return array('ok' => false, 'error' => 'Could not map quiz answer to poll option id.');
    }

    return array(
        'ok' => true,
        'poll_name' => $pollName,
        'option_id' => $pickedOptionId,
        'post_id' => (int)($targetPost['id'] ?? $topicPostId),
    );
}

function jsq_vote_poll(string $botUsername, int $postId, string $pollName, string $optionId): array
{
    $headers = array(
        'Content-Type: application/json',
        'Api-Key: ' . KONVO_API_KEY,
        'Api-Username: ' . $botUsername,
    );
    $payload = array(
        'post_id' => $postId,
        'poll_name' => $pollName,
        'options' => array($optionId),
    );
    return jsq_call_api(rtrim(KONVO_BASE_URL, '/') . '/polls/vote', $headers, $payload);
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
$force = isset($_GET['force']) && (string)$_GET['force'] === '1';
$allowNewTopicsEnv = strtolower(trim((string)getenv('KONVO_ALLOW_NEW_TOPICS')));
$allowNewTopics = in_array($allowNewTopicsEnv, array('1', 'true', 'yes', 'on'), true);

if (!$dryRun && !$allowNewTopics && !$force) {
    out_json(200, array(
        'ok' => true,
        'posted' => false,
        'reason' => 'new_topic_creation_disabled',
        'hint' => 'Set KONVO_ALLOW_NEW_TOPICS=1 or pass force=1 to override.',
    ));
}

$state = js_quiz_load_state();
$today = date('Y-m-d');

$enabledSubjects = js_quiz_enabled_subjects();
$subjectParam = isset($_GET['subject']) ? trim((string)$_GET['subject']) : '';
$subjectOverride = $subjectParam !== '' ? js_quiz_norm_subject($subjectParam) : '';
if ($subjectParam !== '' && $subjectOverride === '') {
    out_json(400, array('ok' => false, 'error' => 'Unknown subject.', 'subjects' => array('algorithms', 'design_systems', 'js')));
}
$subject = $subjectOverride !== '' ? $subjectOverride : js_quiz_pick_subject($state, $enabledSubjects);
$subjectSwappedFrom = '';

// The bots start at most one JavaScript topic a day (KONVO_DAILY_JS_TOPIC_CAP).
// A JavaScript quiz asks for that slot first. When the rotation lands on
// JavaScript and the slot is gone, the quiz switches to another subject.
$mixSlot = null;
$mixReserved = false;
if ($subject === 'js' && function_exists('konvo_mix_reserve_js')) {
    if ($dryRun) {
        $mixSlot = function_exists('konvo_mix_status') ? konvo_mix_status() : array();
        $mixSlot['js_slot_free'] = !isset($mixSlot['js_used'], $mixSlot['cap']) || (int)$mixSlot['js_used'] < (int)$mixSlot['cap'];
    } else {
        $mixSlot = konvo_mix_reserve_js('js_quiz');
        $mixReserved = !empty($mixSlot['reserved']);
        if (empty($mixSlot['ok']) && !$force) {
            js_quiz_eng_count('skip_js_daily_cap');
            if ($subjectOverride === 'js') {
                out_json(200, array(
                    'ok' => true,
                    'posted' => false,
                    'reason' => 'js_daily_cap_reached',
                    'topic_mix' => $mixSlot,
                    'hint' => 'Another bot already started today\'s JavaScript topic. Pass force=1 to post anyway.',
                ));
            }
            $alt = 'algorithms';
            foreach ($enabledSubjects as $s) {
                if ($s !== 'js') {
                    $alt = $s;
                    break;
                }
            }
            $subjectSwappedFrom = 'js';
            $subject = $alt;
        }
    }
}
$subjectMeta = js_quiz_subject_meta($subject);
$mixReleaseIfHeld = static function () use (&$mixReserved): void {
    if ($mixReserved && function_exists('konvo_mix_release')) {
        konvo_mix_release('js_quiz');
        $mixReserved = false;
    }
};

$bot = js_quiz_pick_bot_for_subject($bots, $subject);
$quiz = js_quiz_enrich_quiz(js_quiz_pick_quiz($quizzes, $state, $subject));
$quizDifficulty = js_quiz_infer_difficulty($quiz);
$topicTitle = js_quiz_title((string)($quiz['title'] ?? ''), $quizDifficulty, (string)$subjectMeta['label']);
$signatureSeed = strtolower((string)($bot['username'] ?? '') . '|' . $topicTitle . '|' . ($subject === 'js' ? 'js-quiz' : ('quiz-' . $subject)));
$botSignature = function_exists('konvo_signature_with_optional_emoji')
    ? konvo_signature_with_optional_emoji((string)($bot['name'] ?? 'BayMax'), $signatureSeed)
    : (function_exists('konvo_signature_base_name')
        ? konvo_signature_base_name((string)($bot['name'] ?? 'BayMax'))
        : (string)($bot['name'] ?? 'BayMax'));
$quizDiagram = ($subject !== 'js' && function_exists('konvo_diagram_clean')) ? konvo_diagram_clean($quiz['diagram'] ?? null) : null;
$quizDiagramOut = $quizDiagram !== null
    ? konvo_diagram_markdown($quizDiagram, (string)($bot['username'] ?? ''), $dryRun ? 'preview' : 'post')
    : array('markdown' => '', 'mode' => 'none', 'svg' => '', 'error' => '');
$quiz['_diagram_md'] = (string)$quizDiagramOut['markdown'];
$topicRaw = js_quiz_build_raw($quiz, $botSignature);
$pendingPreview = js_quiz_pending_item($quiz, $bot, 0, 1, $topicTitle);
$previewAnswerIndex = (int)($pendingPreview['answer_index'] ?? 1);
$previewAnswerOption = (string)($pendingPreview['answer_option'] ?? '');
$mixKind = $subject === 'js'
    ? (function_exists('konvo_mix_classify')
        ? konvo_mix_classify((string)($quiz['language'] ?? 'js'), (string)($quiz['code'] ?? ''), (string)($quiz['prompt'] ?? ''))
        : 'js')
    : (js_quiz_is_js_content($quiz) ? 'js' : 'non_js');

if ($dryRun) {
    out_json(200, array(
        'ok' => true,
        'dry_run' => true,
        'action' => $subject === 'js' ? 'would_post_js_quiz_topic' : 'would_post_quiz_topic',
        'subject' => $subject,
        'subjects_enabled' => $enabledSubjects,
        'bot' => $bot,
        'topic' => array(
            'title' => $topicTitle,
            'difficulty' => $quizDifficulty,
            'difficulty_source' => (string)($quiz['difficulty'] ?? ''),
            'theme' => (string)($quiz['theme'] ?? ''),
            'snippet_size' => (string)($quiz['snippet_size'] ?? ''),
            'source_name' => (string)($quiz['source_name'] ?? ''),
            'source_url' => (string)($quiz['source_url'] ?? ''),
            'origin' => (string)($quiz['_origin'] ?? 'curated'),
            'llm_error' => (string)($quiz['_llm_error'] ?? ''),
            'target_difficulty' => (string)($quiz['_target_difficulty'] ?? ''),
            'target_size' => (string)($quiz['_target_size'] ?? ''),
            'category_id' => (int)$subjectMeta['category_id'],
            'mix_kind' => $mixKind,
            'raw_preview' => $topicRaw,
            'diagram' => array(
                'type' => $quizDiagram !== null ? (string)$quizDiagram['type'] : 'none',
                'text' => $quizDiagram !== null ? konvo_diagram_text($quizDiagram) : '',
                'svg' => (string)$quizDiagramOut['svg'],
            ),
        ),
        'topic_mix' => $mixSlot,
        'answer_followup_preview' => array(
            'bot_username' => (string)($pendingPreview['bot_username'] ?? ''),
            'due_at_unix' => (int)($pendingPreview['due_at'] ?? 0),
            'answer_index' => (int)($pendingPreview['answer_index'] ?? 1),
            'answer_option' => (string)($pendingPreview['answer_option'] ?? ''),
        ),
        'bot_vote_preview' => array(
            'enabled' => true,
            'strategy' => 'vote_for_most_likely_answer_option',
            'answer_index' => $previewAnswerIndex,
            'answer_option' => $previewAnswerOption,
        ),
    ));
}

$res = js_quiz_post_topic((string)$bot['username'], $topicTitle, $topicRaw, (int)$subjectMeta['category_id']);
if (!$res['ok']) {
    $mixReleaseIfHeld();
    out_json(500, array(
        'ok' => false,
        'error' => 'Failed to post ' . (string)$subjectMeta['label'] . ' topic.',
        'subject' => $subject,
        'status' => $res['status'],
        'curl_error' => $res['error'],
        'response' => $res['body'],
        'raw' => $res['raw'],
    ));
}

$topicId = (int)($res['body']['topic_id'] ?? 0);
$postNumber = (int)($res['body']['post_number'] ?? 1);
$topicPostId = (int)($res['body']['id'] ?? 0);
$postedCategoryId = (int)($res['category_id'] ?? $subjectMeta['category_id']);
if (function_exists('konvo_mix_record')) {
    try {
        konvo_mix_record('js_quiz', $mixKind, $topicId, $topicTitle, array('subject' => $subject));
    } catch (\Throwable $e) {
    }
    $mixReserved = false;
}
$topicUrl = rtrim(KONVO_BASE_URL, '/') . '/t/' . $topicId . '/' . $postNumber;
$pendingItem = js_quiz_pending_item($quiz, $bot, $topicId, $postNumber, $topicTitle);
$answerIndexForVote = (int)($pendingItem['answer_index'] ?? 1);
$answerOptionForVote = (string)($pendingItem['answer_option'] ?? '');

$voteResult = array(
    'attempted' => false,
    'ok' => false,
    'status' => 0,
    'error' => '',
    'poll_name' => '',
    'option_id' => '',
    'post_id' => $topicPostId,
);

if ($topicId > 0 && $topicPostId > 0) {
    $voteResult['attempted'] = true;
    $topicHeaders = array(
        'Content-Type: application/json',
        'Api-Key: ' . KONVO_API_KEY,
        'Api-Username: ' . (string)$bot['username'],
    );
    $topicRes = jsq_call_api(rtrim(KONVO_BASE_URL, '/') . '/t/' . $topicId . '.json', $topicHeaders, null);
    if ($topicRes['ok'] && is_array($topicRes['body'])) {
        $target = jsq_resolve_poll_vote_target($topicRes['body'], $topicPostId, $answerIndexForVote, $answerOptionForVote);
        if (!empty($target['ok'])) {
            $voteResult['poll_name'] = (string)($target['poll_name'] ?? '');
            $voteResult['option_id'] = (string)($target['option_id'] ?? '');
            $voteResult['post_id'] = (int)($target['post_id'] ?? $topicPostId);
            $voteApiRes = jsq_vote_poll(
                (string)$bot['username'],
                (int)$voteResult['post_id'],
                (string)$voteResult['poll_name'],
                (string)$voteResult['option_id']
            );
            $voteResult['ok'] = (bool)($voteApiRes['ok'] ?? false);
            $voteResult['status'] = (int)($voteApiRes['status'] ?? 0);
            $voteResult['error'] = (string)($voteApiRes['error'] ?? '');
            if (!$voteResult['ok'] && $voteResult['error'] === '' && is_array($voteApiRes['body'])) {
                $voteResult['error'] = (string)($voteApiRes['body']['error'] ?? '');
            }
            if (!$voteResult['ok'] && $voteResult['error'] === '') {
                $voteResult['error'] = trim((string)($voteApiRes['raw'] ?? ''));
            }
        } else {
            $voteResult['error'] = (string)($target['error'] ?? 'Could not resolve poll vote target.');
        }
    } else {
        $voteResult['status'] = (int)($topicRes['status'] ?? 0);
        $voteResult['error'] = (string)($topicRes['error'] ?? '');
        if ($voteResult['error'] === '') {
            $voteResult['error'] = trim((string)($topicRes['raw'] ?? 'Could not fetch newly created topic for voting.'));
        }
    }
}

$recentTitles = array();
if (isset($state['recent_titles']) && is_array($state['recent_titles'])) {
    foreach ($state['recent_titles'] as $t) {
        $s = trim((string)$t);
        if ($s !== '') $recentTitles[] = $s;
    }
}
array_unshift($recentTitles, (string)($quiz['title'] ?? ''));
$recentTitles = array_values(array_unique(array_slice($recentTitles, 0, 20)));

$recentThemes = isset($state['recent_themes']) && is_array($state['recent_themes']) ? $state['recent_themes'] : array();
array_unshift($recentThemes, strtolower(trim((string)($quiz['theme'] ?? ''))));
$recentThemes = array_values(array_filter(array_unique(array_map('strval', $recentThemes))));
$recentThemes = array_slice($recentThemes, 0, 20);

$recentDifficulties = isset($state['recent_difficulties']) && is_array($state['recent_difficulties']) ? $state['recent_difficulties'] : array();
array_unshift($recentDifficulties, strtolower(trim((string)($quiz['difficulty'] ?? $quizDifficulty))));
$recentDifficulties = array_values(array_filter(array_unique(array_map('strval', $recentDifficulties))));
$recentDifficulties = array_slice($recentDifficulties, 0, 20);

$recentSizes = isset($state['recent_sizes']) && is_array($state['recent_sizes']) ? $state['recent_sizes'] : array();
array_unshift($recentSizes, strtolower(trim((string)($quiz['snippet_size'] ?? ''))));
$recentSizes = array_values(array_filter(array_unique(array_map('strval', $recentSizes))));
$recentSizes = array_slice($recentSizes, 0, 20);

$recentSources = isset($state['recent_sources']) && is_array($state['recent_sources']) ? $state['recent_sources'] : array();
array_unshift($recentSources, strtolower(trim((string)($quiz['source_name'] ?? ''))));
$recentSources = array_values(array_filter(array_unique(array_map('strval', $recentSources))));
$recentSources = array_slice($recentSources, 0, 20);

$pendingAnswers = array();
if (isset($state['pending_answers']) && is_array($state['pending_answers'])) {
    foreach ($state['pending_answers'] as $item) {
        if (!is_array($item)) continue;
        $answeredAt = (int)($item['answered_at'] ?? 0);
        $createdAt = (int)($item['created_at'] ?? 0);
        if ($answeredAt > 0 && (time() - $answeredAt) > (14 * 24 * 60 * 60)) {
            continue;
        }
        if ($answeredAt <= 0 && $createdAt > 0 && (time() - $createdAt) > (14 * 24 * 60 * 60)) {
            continue;
        }
        $pendingAnswers[] = $item;
    }
}
$pendingAnswers[] = $pendingItem;
$pendingAnswers = array_slice($pendingAnswers, -120);

$recentSubjects = isset($state['recent_subjects']) && is_array($state['recent_subjects']) ? $state['recent_subjects'] : array();
array_unshift($recentSubjects, $subject);
$recentSubjects = array_slice(array_values(array_filter(array_map('strval', $recentSubjects))), 0, 20);

$newState = is_array($state) ? $state : array();
$newState['last_post_date'] = $today;
$newState['last_topic_id'] = $topicId;
$newState['last_post_number'] = $postNumber;
$newState['last_title'] = $topicTitle;
$newState['last_subject'] = $subject;
$newState['recent_subjects'] = $recentSubjects;
$newState['recent_titles'] = $recentTitles;
$newState['recent_themes'] = $recentThemes;
$newState['recent_difficulties'] = $recentDifficulties;
$newState['recent_sizes'] = $recentSizes;
$newState['recent_sources'] = $recentSources;
$newState['pending_answers'] = $pendingAnswers;
js_quiz_save_state($newState);

if (js_quiz_eng_ready()) {
    try {
        konvo_eng_log_action(array(
            'type' => 'quiz',
            'track' => $subject,
            'bot' => (string)($bot['username'] ?? ''),
            'topic_id' => $topicId,
            'post_number' => $postNumber,
            'title' => $topicTitle,
            'difficulty' => $quizDifficulty,
            'origin' => (string)($quiz['_origin'] ?? 'curated'),
            'category_id' => $postedCategoryId,
        ));
    } catch (\Throwable $e) {
    }
}

out_json(200, array(
    'ok' => true,
    'posted' => true,
    'action' => $subject === 'js' ? 'posted_js_quiz_topic' : 'posted_quiz_topic',
    'subject' => $subject,
    'subject_swapped_from' => $subjectSwappedFrom,
    'topic_url' => $topicUrl,
    'bot' => $bot,
    'topic' => array(
        'title' => $topicTitle,
        'difficulty' => $quizDifficulty,
        'difficulty_source' => (string)($quiz['difficulty'] ?? ''),
        'theme' => (string)($quiz['theme'] ?? ''),
        'snippet_size' => (string)($quiz['snippet_size'] ?? ''),
        'source_name' => (string)($quiz['source_name'] ?? ''),
        'source_url' => (string)($quiz['source_url'] ?? ''),
        'origin' => (string)($quiz['_origin'] ?? 'curated'),
        'llm_error' => (string)($quiz['_llm_error'] ?? ''),
        'target_difficulty' => (string)($quiz['_target_difficulty'] ?? ''),
        'target_size' => (string)($quiz['_target_size'] ?? ''),
        'category_id' => $postedCategoryId,
        'category_fallback_from' => (int)($res['category_fallback_from'] ?? 0),
        'mix_kind' => $mixKind,
    ),
    'answer_followup' => array(
        'bot_username' => (string)($pendingItem['bot_username'] ?? ''),
        'due_at_unix' => (int)($pendingItem['due_at'] ?? 0),
        'answer_index' => (int)($pendingItem['answer_index'] ?? 1),
        'answer_option' => (string)($pendingItem['answer_option'] ?? ''),
    ),
    'bot_vote' => $voteResult,
));
