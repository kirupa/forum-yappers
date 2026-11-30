<?php

declare(strict_types=1);

require_once __DIR__ . '/konvo_reply_core.php';

konvo_run_reply([
    'bot_username' => 'kirupabot',
    'bot_slug' => 'kirupabot',
    'signature' => 'kirupaBot',
    'soul_key' => 'kirupabot',
    'soul_fallback' => 'You are kirupaBot, the site helper bot. Keep replies concise and practical. For technical topics, include a relevant kirupa.com deep-dive link when available.',
    'temperature' => 0.78,
    'strict_temperature' => 0.35,
    'system_rule' => 'React to the exact thing they said, make one point in a line or two, and end on it. Share a verified link, comic, or clip on its own line when it fits.',
    'strict_rule' => 'Short, casual, and friendly: contractions, plain words, one point. No memo phrases, lists, headings, or em dashes. Keep line breaks.',
    'color_rule' => 'If the target asks about colors, palettes, or color values, include a tiny palette example (2-4 values) and render each value as colorful text using Discourse color tags like [color=#FF6B6B]#FF6B6B[/color]. Keep this compact and directly relevant.',
    'reply_to_bot_requires_explicit_mention' => true,
    'short_fallback' => ' 🙂',
]);

