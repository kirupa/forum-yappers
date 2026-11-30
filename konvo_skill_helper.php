<?php

declare(strict_types=1);

function konvo_load_skill_file(string $relativePath, string $fallback = ''): string
{
    $safePath = ltrim($relativePath, '/');
    $path = __DIR__ . '/' . $safePath;
    if (!is_file($path) || !is_readable($path)) {
        return trim($fallback);
    }

    $contents = file_get_contents($path);
    if ($contents === false) {
        return trim($fallback);
    }

    $contents = trim((string)$contents);
    return $contents !== '' ? $contents : trim($fallback);
}

function konvo_load_konvo_skill(string $fallback = ''): string
{
    return konvo_load_skill_file('skills/konvo-forum/SKILL.md', $fallback);
}

/**
 * The KONVO voice rules, wrapped in an explicit precedence statement.
 *
 * This is appended once per prompt by konvo_compose_forum_persona_system_prompt().
 * Note there are two copies of that composer (konvo_forum_prompt_helper.php and
 * konvo_reply_core.php); both call this, so both stay in sync.
 */
function konvo_style_precedence_block(): string
{
    $skill = konvo_load_konvo_skill();
    $extra = konvo_engagement_rules_block();
    if ($skill === '') {
        return $extra;
    }
    return "PRECEDENCE OF STYLE RULES (read this before writing)\n"
        . "The KONVO voice rules below, together with your persona SOUL above, outrank\n"
        . "every other style instruction in this prompt. Where anything conflicts, follow\n"
        . "KONVO and your SOUL. Your SOUL decides who is speaking; KONVO decides how the\n"
        . "writing sounds. Neither is a suggestion.\n\n"
        . $skill
        . ($extra !== '' ? "\n\n" . $extra : '');
}

/**
 * Trust and playbook rules from the engagement layer (konvo_engagement_lib.php).
 * Empty unless those flags are on; empty if the file is missing or anything fails.
 */
function konvo_engagement_rules_block(): string
{
    try {
        if (!function_exists('konvo_engagement_prompt_block_safe') && is_file(__DIR__ . '/konvo_engagement_lib.php')) {
            require_once __DIR__ . '/konvo_engagement_lib.php';
        }
        return function_exists('konvo_engagement_prompt_block_safe')
            ? trim((string)konvo_engagement_prompt_block_safe())
            : '';
    } catch (\Throwable $e) {
        return '';
    }
}

/**
 * Previously concatenated the humanizer and stop-slop skills. Neither file was
 * ever deployed, so this returned an empty string and injected nothing. KONVO now
 * supersedes both and is injected by the persona composer instead, which keeps it
 * to exactly one copy per prompt.
 */
function konvo_load_writing_style_skills(): string
{
    return '';
}
