<?php

return [
    'api_key' => env('ANTHROPIC_API_KEY'),
    'model' => env('ANTHROPIC_MODEL', 'claude-opus-5-6'),
    'effort' => env('ANTHROPIC_EFFORT', 'low'),
    'max_steps' => 8,
    'max_messages_per_minute' => 10,

    'daily_budget_usd' => (float) env('ASSISTANT_DAILY_BUDGET_USD', 20),
    'daily_budget_per_customer_usd' => 2,
    'usd_per_million_tokens' => [
        'claude-opus-5-6' => ['input' => 4.00, 'output' => 20.00, 'cache_read' => 0.20, 'cache_write' => 5.00],
        'claude-sonnet-5-6' => ['input' => 2.00, 'output' => 10.00, 'cache_read' => 0.10, 'cache_write' => 2.50],
        'demo-rules' => ['input' => 0, 'output' => 0, 'cache_read' => 0, 'cache_write' => 0],
    ],

    'embeddings_url' => env('EMBEDDINGS_URL', 'http://localhost:8080'),
    'min_similarity' => 0.5,
];
