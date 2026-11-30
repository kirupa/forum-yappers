<?php

/*
 * Shared LLM transport. Uses the site's OpenAI client when installed; older
 * installations retain Gemini. A failed request never switches providers.
 *
 * The filename and konvo_anthropic_chat_json() are historical: 30+ workers
 * already require this file and call that function, so both names are kept.
 * Treat this as "the LLM client".
 *
 * Unlike the OpenAI swap, this is a real translation layer. Call sites speak
 * OpenAI chat-completions and read choices[0].message.content, while Gemini
 * wants a different request and returns a different response:
 *
 *   messages[]                 -> contents[] with role user|model
 *   role "system"              -> systemInstruction (Gemini rejects it inline)
 *   role "assistant"           -> "model"
 *   temperature / max_tokens   -> generationConfig.{temperature,maxOutputTokens}
 *   choices[0].message.content <- candidates[0].content.parts[].text
 *
 * All supported historical selections use the cheapest standard text model
 * in konvo_runtime_model(). There is no automatic upgrade on failure.
 * Gemini 2.5 Flash-Lite does not think by default. Any reported thinking is
 * still charged at the output rate.
 */

declare(strict_types=1);

require_once __DIR__ . '/konvo_runtime.php';
require_once __DIR__ . '/konvo_soul_helper.php';

if (!defined('KONVO_LLM_API_KEY')) {
    konvo_runtime_model();
    $k = function_exists('kirupa_openai_setting') ? trim(kirupa_openai_setting('OPENAI_API_KEY'))
        : trim((string)getenv('GEMINI_API_KEY'));
    if ($k === '' && !function_exists('kirupa_openai_setting')) $k = trim((string)getenv('GOOGLE_API_KEY'));
    define('KONVO_LLM_API_KEY', $k);
}
// Back-compat: workers guard on this constant before doing any work.
if (!defined('KONVO_ANTHROPIC_API_KEY')) {
    define('KONVO_ANTHROPIC_API_KEY', KONVO_LLM_API_KEY);
}
// Every call is written to the AI spending ledger shown on /dashboard/chat.htm#ai.
if (is_file(__DIR__ . '/kirupabot/ai_usage.php')) {
    require_once __DIR__ . '/kirupabot/ai_usage.php';
}

if (!function_exists('konvo_llm_record_usage')) {
    /** Optional payload keys kirupa_usage_source / kirupa_usage_label name the caller; otherwise the entry script does. */
    function konvo_llm_record_usage(array $payload, string $model, bool $ok, int $status, array $usage, float $startedAt): void
    {
        if (!function_exists('kirupa_ai_usage_record')) {
            return;
        }
        kirupa_ai_usage_record(array(
            'source' => (string)($payload['kirupa_usage_source'] ?? ''),
            'label' => (string)($payload['kirupa_usage_label'] ?? ''),
            'provider' => 'gemini',
            'model' => $model,
            'ok' => $ok,
            'http_status' => $status,
            'input_tokens' => (int)($usage['promptTokenCount'] ?? 0),
            'output_tokens' => (int)($usage['candidatesTokenCount'] ?? 0),
            'thinking_tokens' => (int)($usage['thoughtsTokenCount'] ?? 0),
            'cached_tokens' => (int)($usage['cachedContentTokenCount'] ?? 0),
            'duration_ms' => (int)round((microtime(true) - $startedAt) * 1000),
        ));
    }
}

if (!defined('KONVO_LLM_BASE')) {
    define('KONVO_LLM_BASE', 'https://generativelanguage.googleapis.com/v1beta/models/');
}

if (!function_exists('konvo_llm_map_model')) {
    function konvo_llm_map_model(string $model): string
    {
        $m = trim($model);
        // Preserve legacy callers without letting old literals or environment
        // settings bypass the owner's cheapest-model requirement.
        switch ($m) {
            case '':
            case 'gpt-5-nano':
            case 'gemini-2.5-flash-lite':
            case 'gemini-2.5-flash':
            case 'gemini-3.1-flash-lite':
            case 'gemini-3.8-flash':
            case 'gpt-5.4-nano':
            case 'claude-haiku-4-5':
            case 'gpt-5.4-mini':
            case 'gpt-5.2':
            case 'claude-sonnet-5':
            case 'gpt-5.4':
            case 'claude-opus-5':
            case 'claude-fable-5':
                return konvo_runtime_model();
        }
        return $m;
    }
}

/** Only these accept thinkingConfig; the lite models reject it with a 400. */
if (!function_exists('konvo_llm_supports_thinking_budget')) {
    function konvo_llm_supports_thinking_budget(string $model): bool
    {
        $m = strtolower(trim($model));
        // Lite variants are inconsistent -- 3.1-flash-lite accepts the parameter
        // while 3.5-flash-lite and flash-lite-latest reject it with a 400 -- and
        // none of them think by default, so none of them need it. Image and TTS
        // variants are not chat models.
        if (strpos($m, '-lite') !== false || strpos($m, '-image') !== false || strpos($m, '-tts') !== false) {
            return false;
        }
        // 3.x flash/pro DO think by default and bill it at the output rate, which
        // also silently eats maxOutputTokens and returns an empty candidate.
        return (bool)preg_match('/^gemini-(3\.\d+|3|2\.5)-(flash|pro)/', $m);
    }
}

if (!function_exists('konvo_llm_chat_unmetered')) {
    function konvo_llm_chat_unmetered(array $payload, int $timeoutSeconds = 60): array
    {
        if (function_exists('kirupa_openai_request')) {
            $result = kirupa_openai_request($payload, $timeoutSeconds);
            $usage = $result['body']['usage'] ?? null;
            if (is_array($usage)) {
                // OpenAI completion_tokens already includes reasoning tokens.
                $result['usage'] = [
                    'promptTokenCount' => $usage['prompt_tokens'] ?? null,
                    'candidatesTokenCount' => $usage['completion_tokens'] ?? null,
                    'totalTokenCount' => $usage['total_tokens'] ?? null,
                ];
            }
            return $result;
        }
        if (KONVO_LLM_API_KEY === '') {
            return array('ok' => false, 'error' => 'GEMINI_API_KEY missing.');
        }
        if (!function_exists('curl_init')) {
            return array('ok' => false, 'error' => 'curl_init unavailable.');
        }

        $model = konvo_llm_map_model((string)($payload['model'] ?? ''));

        // System turns are collected separately; Gemini takes them as a
        // dedicated systemInstruction rather than as a role inside contents.
        $system = '';
        $contents = array();
        foreach ((array)($payload['messages'] ?? array()) as $m) {
            if (!is_array($m)) continue;
            $role = (string)($m['role'] ?? '');
            $text = (string)($m['content'] ?? '');
            if ($text === '') continue;
            if ($role === 'system') {
                $system = ($system !== '' ? $system . "\n\n" : '') . $text;
                continue;
            }
            if ($role !== 'user' && $role !== 'assistant') continue;
            $contents[] = array(
                'role' => ($role === 'assistant') ? 'model' : 'user',
                'parts' => array(array('text' => $text)),
            );
        }
        if ($contents === array()) {
            return array('ok' => false, 'error' => 'No user/assistant messages to send.');
        }

        $budget = (int)($payload['max_tokens'] ?? ($payload['max_completion_tokens'] ?? 2048));
        if ($budget < 1) $budget = 2048;

        $genCfg = array('maxOutputTokens' => $budget);
        if (isset($payload['temperature'])) {
            $genCfg['temperature'] = (float)$payload['temperature'];
        }
        if (($payload['response_format']['type'] ?? '') === 'json_object') {
            $genCfg['responseMimeType'] = 'application/json';
        } elseif (($payload['response_format']['type'] ?? '') === 'json_schema') {
            $schema = $payload['response_format']['json_schema']['schema'] ?? null;
            if (!is_array($schema)) return ['ok' => false, 'status' => 400, 'error' => 'Missing structured response schema.'];
            $genCfg['responseMimeType'] = 'application/json';
            $genCfg['responseJsonSchema'] = $schema;
        }
        // Thinking is billed at the output rate, and nothing here needs it.
        if (konvo_llm_supports_thinking_budget($model)) {
            $genCfg['thinkingConfig'] = array('thinkingBudget' => 0);
        }

        $body = array('contents' => $contents, 'generationConfig' => $genCfg);
        if ($system !== '') {
            $body['systemInstruction'] = array('parts' => array(array('text' => $system)));
        }

        $startedAt = microtime(true);
        $retryAfter = 0;
        $ch = curl_init(KONVO_LLM_BASE . rawurlencode($model) . ':generateContent');
        curl_setopt_array($ch, array(
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $timeoutSeconds,
            CURLOPT_CONNECTTIMEOUT => 12,
            CURLOPT_HEADERFUNCTION => static function ($ch, $line) use (&$retryAfter) {
                if (stripos($line, 'Retry-After:') === 0) {
                    $value = trim(substr($line, strlen('Retry-After:')));
                    $retryAfter = ctype_digit($value) ? (int)$value : max(0, (strtotime($value) ?: time()) - time());
                }
                return strlen($line);
            },
            CURLOPT_HTTPHEADER => array(
                'Content-Type: application/json',
                'x-goog-api-key: ' . KONVO_LLM_API_KEY,
            ),
            CURLOPT_POSTFIELDS => json_encode($body, JSON_UNESCAPED_SLASHES),
        ));
        $raw = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $err = curl_error($ch);
        unset($ch);

        if ($raw === false || $err !== '') {
            konvo_llm_record_usage($payload, $model, false, $status, array(), $startedAt);
            return array('ok' => false, 'error' => ($err !== '' ? $err : 'LLM request failed.'), 'status' => $status);
        }

        $decoded = json_decode((string)$raw, true);
        // Failed and empty responses still cost money when the API reports tokens for them.
        $usage = is_array($decoded) && isset($decoded['usageMetadata']) && is_array($decoded['usageMetadata'])
            ? $decoded['usageMetadata']
            : array();
        if (!is_array($decoded)) {
            konvo_llm_record_usage($payload, $model, false, $status, array(), $startedAt);
            return array('ok' => false, 'error' => 'LLM JSON decode failed.', 'raw' => substr((string)$raw, 0, 300), 'status' => $status);
        }
        if ($status < 200 || $status >= 300) {
            konvo_llm_record_usage($payload, $model, false, $status, $usage, $startedAt);
            $msg = isset($decoded['error']['message']) ? (string)$decoded['error']['message'] : ('LLM returned status ' . $status);
            return array('ok' => false, 'error' => $msg, 'body' => $decoded, 'status' => $status, 'retry_after' => $retryAfter);
        }

        $cand = isset($decoded['candidates'][0]) && is_array($decoded['candidates'][0])
            ? $decoded['candidates'][0]
            : array();
        $text = '';
        foreach ((array)($cand['content']['parts'] ?? array()) as $part) {
            if (is_array($part) && isset($part['text']) && empty($part['thought'])) $text .= (string)$part['text'];
        }
        $finish = (string)($cand['finishReason'] ?? '');

        if (trim($text) === '' || $finish !== 'STOP') {
            // Safety block, recitation block, or the budget was exhausted.
            // Surface as a failure so the caller retries rather than posting
            // an empty body.
            konvo_llm_record_usage($payload, $model, false, $status, $usage, $startedAt);
            $why = $finish !== '' ? $finish : 'unknown';
            if (isset($decoded['promptFeedback']['blockReason'])) {
                $why = 'prompt blocked: ' . (string)$decoded['promptFeedback']['blockReason'];
            }
            return array(
                'ok' => false,
                'error' => 'LLM returned empty or incomplete content (' . $why . ').',
                'status' => $status,
                'body' => $decoded,
            );
        }

        konvo_llm_record_usage($payload, $model, true, $status, $usage, $startedAt);

        // Re-shape into what every call site expects.
        $compat = array(
            'choices' => array(
                array(
                    'message' => array('role' => 'assistant', 'content' => $text),
                    'finish_reason' => strtolower($finish),
                ),
            ),
            'model' => $model,
            'usage' => array(
                'prompt_tokens' => (int)($usage['promptTokenCount'] ?? 0),
                'completion_tokens' => (int)($usage['candidatesTokenCount'] ?? 0),
                'total_tokens' => (int)($usage['totalTokenCount'] ?? 0),
                'thinking_tokens' => (int)($usage['thoughtsTokenCount'] ?? 0),
            ),
        );
        return array('ok' => true, 'body' => $compat, 'usage' => $usage, 'status' => $status);
    }
}

function konvo_llm_chat_json_once(array $payload, int $timeoutSeconds = 60): array
{
    $reservation = null;
    try {
        $cfg = konvo_runtime_config();
        if (empty($payload['messages']) || !is_array($payload['messages'])) {
            return ['ok' => false, 'status' => 400, 'error' => 'Nonempty messages are required.'];
        }
        $payload['model'] = konvo_llm_map_model((string)($payload['model'] ?? ''));
        $payload['max_tokens'] = min((int)$cfg['max_output_tokens'],
            max(1, (int)($payload['max_tokens'] ?? $payload['max_completion_tokens'] ?? 1024)));
        // Shared identity rules ride on every call, once. Drafters that already put them in
        // their own system prompt are not given a second copy.
        $trust = konvo_community_trust_prompt();
        $carried = false;
        foreach ($payload['messages'] as $m) $carried = $carried || str_contains((string)($m['content'] ?? ''), $trust);
        array_unshift($payload['messages'], ['role' => 'system',
            'content' => ($carried ? '' : $trust . "\n\n") . konvo_soul_pronoun_prompt()]);
        $encoded = json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
        if (strlen($encoded) > (int)$cfg['max_input_bytes']) {
            return ['ok' => false, 'status' => 413, 'error' => 'Prompt exceeds the configured input budget.'];
        }
        if (KONVO_LLM_API_KEY === '') return ['ok' => false, 'status' => 0, 'error' => 'Configured model API key missing.'];
        $inputBound = strlen($encoded) + 1024;
        if (function_exists('kirupa_openai_body')) {
            $body = kirupa_openai_body($payload);
            if ($body['model'] !== $payload['model'] || $body['max_completion_tokens'] > (int)$cfg['max_output_tokens']) {
                return ['ok' => false, 'status' => 403, 'error' => 'Provider configuration exceeds forum model or token limits.'];
            }
            $payload['max_tokens'] = $body['max_completion_tokens'];
            $inputBound = strlen(json_encode($body, JSON_THROW_ON_ERROR)) + 1024 + 128 * count($body['messages']);
        }
        // UTF-8 bytes plus protocol overhead is deliberately more conservative than chars/4.
        $reservation = konvo_budget_reserve($payload['model'], $inputBound, $payload['max_tokens']);
        if (empty($reservation['ok'])) return $reservation;
        $result = konvo_llm_chat_unmetered($payload, $timeoutSeconds);
        $usage = $result['usage'] ?? $result['body']['usageMetadata'] ?? null;
        konvo_budget_settle($reservation['id'], ['usage' => $usage, 'status' => $result['status'] ?? 0, 'ok' => !empty($result['ok']),
            'error' => $result['error'] ?? '', 'retry_after' => $result['retry_after'] ?? 0]);
        return $result;
    } catch (Throwable $e) {
        // Keep a reservation on uncertain failures. Failing open can spend the whole balance.
        error_log('Konvo LLM stopped: ' . $e->getMessage());
        return ['ok' => false, 'status' => 503, 'error' => $e->getMessage()];
    }
}

function konvo_llm_chat_json(array $payload, int $timeoutSeconds = 60): array
{
    $result = konvo_llm_chat_json_once($payload, $timeoutSeconds);
    $state = konvo_llm_failure_state();
    konvo_llm_failure_state([
        'failure' => !empty($result['ok']) ? $state['failure']
            : ['error' => (string)($result['error'] ?? ''), 'status' => (int)($result['status'] ?? 0)],
        'last_ok' => !empty($result['ok']),
    ]);
    return $result;
}

if (!function_exists('konvo_anthropic_last_failure')) {
    // Remembers the most recent failed LLM call (and whether the last call
    // succeeded) so workers can skip posting instead of falling back to canned text.
    function konvo_llm_failure_state(?array $set = null): array
    {
        static $state = array('failure' => array(), 'last_ok' => true);
        if ($set !== null) {
            $state = $set;
        }
        return $state;
    }

    function konvo_anthropic_last_failure(): array
    {
        $st = konvo_llm_failure_state();
        return (array)$st['failure'];
    }

    function konvo_anthropic_unavailable(): bool
    {
        if (KONVO_LLM_API_KEY === '') {
            return true;
        }
        $st = konvo_llm_failure_state();
        return !$st['last_ok'];
    }
}

if (!function_exists('konvo_anthropic_chat_json')) {
    function konvo_anthropic_chat_json(array $payload, int $timeoutSeconds = 60): array
    {
        return konvo_llm_chat_json($payload, $timeoutSeconds);
    }
}
if (!function_exists('konvo_anthropic_map_model')) {
    function konvo_anthropic_map_model(string $model): string
    {
        return konvo_llm_map_model($model);
    }
}
