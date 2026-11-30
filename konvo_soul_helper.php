<?php

declare(strict_types=1);

require_once __DIR__ . '/konvo_runtime.php';

function konvo_normalize_soul_key(string $botKey): string
{
    $key = strtolower(trim($botKey));
    return match ($key) {
        'mechaprime' => 'mechaprime',
        'yoshiii' => 'yoshiii',
        'bobamilk' => 'bobamilk',
        'wafflefries' => 'wafflefries',
        'vaultboy' => 'vaultboy',
        'quelly' => 'quelly',
        'sora' => 'sora',
        'sarah_connor' => 'sarah_connor',
        'sarahconnor' => 'sarah_connor',
        'ellen1979' => 'ellen1979',
        'arthurdent' => 'arthurdent',
        'hariseldon' => 'hariseldon',
        'baymax' => 'baymax',
        'kirupabot' => 'kirupabot',
        default => preg_replace('/[^a-z0-9_-]/', '', $key) ?? '',
    };
}

function konvo_load_soul(string $botKey, string $fallback = ''): string
{
    $normalized = konvo_normalize_soul_key($botKey);
    if ($normalized === '') {
        return trim($fallback);
    }

    $path = __DIR__ . '/souls/' . $normalized . '.SOUL.md';
    if (!is_file($path) || !is_readable($path)) {
        return trim($fallback);
    }

    $contents = file_get_contents($path);
    if ($contents === false) {
        return trim($fallback);
    }

    $contents = trim((string)$contents);
    if (konvo_runtime_enabled() && $contents !== '') {
        $sections = [];
        foreach (["How I Talk", "What I Know (and Don't)"] as $heading) {
            if (preg_match('/^## ' . preg_quote($heading, '/') . '\s*\n(.*?)(?=^## |\z)/ms', $contents, $m)) {
                $sections[] = trim($m[1]);
            }
        }
        $voice = str_replace('WEAK/SILENT:', 'Less familiar (curious is fine, bluffing is not):', implode("\n", $sections));
        $pronouns = konvo_soul_pronoun_map()[$normalized] ?? '';
        // The shared trust prompt rides on every model call (konvo_llm_chat_json_once), so it is not repeated here.
        return "AI forum persona: " . $normalized . ". Voice and interests, not a human biography:\n"
            . ($pronouns !== '' ? 'Pronouns: ' . $pronouns . "\n" : '')
            . $voice;
    }
    return $contents !== '' ? $contents : trim($fallback);
}

function konvo_soul_pronoun_map(): array
{
    static $pronouns = null;
    if ($pronouns !== null) return $pronouns;
    $paths = glob(__DIR__ . '/souls/*.SOUL.md');
    if ($paths === false) throw new RuntimeException('Cannot list persona soul files.');
    $map = [];
    foreach ($paths as $path) {
        $contents = file_get_contents($path);
        if ($contents === false) throw new RuntimeException('Cannot read persona soul: ' . basename($path));
        // Only explicit identity metadata counts, never pronouns belonging to a
        // partner, relative, quotation, or fictional anecdote in the biography.
        $header = preg_split('/^## /m', $contents, 2)[0];
        if (!preg_match('/^Pronouns:[ \t]*(.*)$/mi', $header, $match)) continue;
        $value = strtolower(trim($match[1]));
        if (!preg_match('~^[a-z]+(?:/[a-z]+){1,4}$~', $value)) {
            throw new RuntimeException('Invalid persona pronouns: ' . basename($path));
        }
        $map[konvo_normalize_soul_key(basename($path, '.SOUL.md'))] = $value;
    }
    $pronouns = $map;
    return $pronouns;
}

function konvo_soul_pronoun_prompt(): string
{
    $rows = [];
    foreach (konvo_soul_pronoun_map() as $account => $pronouns) $rows[] = $account . ': ' . $pronouns;
    return "Bot pronouns: " . implode('; ', $rows) . ". Use them when you mention these accounts, and never swap a "
        . "known she/her or he/him for they/them. For anyone else, use the pronouns the thread uses, or their name.";
}
