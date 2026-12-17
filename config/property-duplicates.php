<?php

return [
    'enabled' => env('PROPERTY_DUPLICATE_ENGINE_ENABLED', true),
    'mode' => env('PROPERTY_DUPLICATE_MODE', 'shadow'),
    'photos' => env('PROPERTY_DUPLICATE_PHOTO_HASH_ENABLED', true),
    'version' => '1.0',
    'queue' => 'property-duplicates',
    'ai' => [
        'enabled' => env('PROPERTY_DUPLICATE_AI_ENABLED', false),
        // Use the chat relay with a separate vision model and budget.
        'auto_redact' => env('PROPERTY_DUPLICATE_AUTO_REDACT', false),
        'reviewed_dir' => env('PROPERTY_DUPLICATE_REVIEWED_DIR'),
        'model' => 'gpt-5.4-mini',
        'daily_limit' => (int) env('PROPERTY_DUPLICATE_AI_DAILY_LIMIT', 100),
        'budget_cents' => (int) env('PROPERTY_DUPLICATE_AI_BUDGET_CENTS', 500),
        'reserve_cents' => (int) env('PROPERTY_DUPLICATE_AI_RESERVE_CENTS', 5),
        'input_per_million' => (float) env('PROPERTY_DUPLICATE_AI_INPUT_USD', 0.75),
        'output_per_million' => (float) env('PROPERTY_DUPLICATE_AI_OUTPUT_USD', 4.5),
    ],
];
