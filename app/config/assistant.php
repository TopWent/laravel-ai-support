<?php

return [
    // Tried in this order. A provider without a key in .env is skipped.
    'models' => [
        'openrouter' => 'mistralai/mistral-5-flash',
        'openrouter-backup' => 'anthropic/claude-haiku-5.5',
        'replicate' => 'openai/gpt-5.6-luna',
        'anthropic' => 'claude-haiku-5-5',
    ],

    'max_history_tokens' => 4000,
    'max_messages_per_minute' => 10,

    'daily_budget_usd' => (float) env('ASSISTANT_DAILY_BUDGET_USD', 10),
    'daily_budget_per_customer_usd' => 0.5,
    // Used when a reply doesn't say what it cost. Only OpenRouter's replies do.
    'usd_per_million_tokens' => [
        'mistralai/mistral-5-flash' => ['input' => 0.21, 'output' => 0.60],
        'anthropic/claude-haiku-5.5' => ['input' => 0.10, 'output' => 0.50],
        'openai/gpt-5.6-luna' => ['input' => 1.00, 'output' => 6.00],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50],
        'demo-rules' => ['input' => 0, 'output' => 0],
    ],

    'embeddings_url' => env('EMBEDDINGS_URL', 'http://localhost:8080'),
    'min_similarity' => 0.5,
];
