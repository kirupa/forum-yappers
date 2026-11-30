<?php

declare(strict_types=1);

require_once __DIR__ . '/kirupabot/openai_client.php';
// Preserve the live forum's community controls when its runtime is installed.
if (is_file(__DIR__ . '/konvo_runtime.php')) {
    require_once __DIR__ . '/konvo_runtime.php';
}

function konvo_model_tiers(): array
{
    return array_fill_keys(['xs', 's', 'm', 'l'], KIRUPA_OPENAI_MODEL);
}

function konvo_model_for_task(string $task, array $ctx = []): string
{
    return KIRUPA_OPENAI_MODEL;
}
