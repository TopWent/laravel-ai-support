<?php

return [
    'default' => 'openrouter',

    'providers' => [
        'openrouter' => ['driver' => 'openrouter', 'key' => env('OPENROUTER_API_KEY')],
        'openrouter-backup' => ['driver' => 'openrouter', 'key' => env('OPENROUTER_API_KEY')],
        'replicate' => ['driver' => 'replicate', 'key' => env('REPLICATE_API_TOKEN')],
        'anthropic' => ['driver' => 'anthropic', 'key' => env('ANTHROPIC_API_KEY')],
    ],
];
