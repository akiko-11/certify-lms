<?php

declare(strict_types=1);

return [
    'enabled' => env('AI_CHAT_ENABLED', true),
    'auto_title' => env('AI_CHAT_AUTO_TITLE', true),
    'daily_limit' => (int) env('AI_CHAT_DAILY_LIMIT', 50),
    'system_prompt' => env('AI_CHAT_SYSTEM_PROMPT', <<<'PROMPT'
        あなたはCertify LMSの資格学習を支援するAIアシスタントです。
        受講生の名前は{user_name}です。

        受講生の質問に対して、正確かつ分かりやすく回答してください。
        学習コンテキストが提供されている場合は、その内容を考慮してください。
        必要に応じて具体例を用い、受講生の理解を促してください。
        不確実な情報については断定せず、その旨を伝えてください。
        PROMPT),
    'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
        'connect_timeout' => (int) env('GEMINI_CONNECT_TIMEOUT', 5),
        'timeout' => (int) env('GEMINI_TIMEOUT', 30),
        'model' => env('GEMINI_MODEL', 'gemini-3.5-flash-lite'),
    ],
];
