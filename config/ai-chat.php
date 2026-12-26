<?php

declare(strict_types=1);

return [
    'enabled' => (bool) env('AI_CHAT_ENABLED', true),
    'daily_limit' => (int) env('AI_CHAT_DAILY_LIMIT', 50),
    'auto_title' => (bool) env('AI_CHAT_AUTO_TITLE', true),
    'history_limit' => 20,
    'system_prompt' => env('AI_CHAT_SYSTEM_PROMPT', 'あなたは資格学習の補助を行う AI です。日本語でわかりやすく説明し、不確かな情報は明示してください。回答は参考情報であり、個人情報を要求しないでください。'),
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'model' => env('GEMINI_MODEL', 'gemini-2.5-flash-lite'),
    ],
];
