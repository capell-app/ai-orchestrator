<?php

declare(strict_types=1);

return [
    'currency' => 'USD',

    /*
     * Price per one million tokens, in the currency above. The longest model name prefix that
     * matches wins; "default" is used for any model that matches none. Providers change their
     * prices, so check these against your provider's price list.
     */
    'prices' => [
        'default' => ['input' => 5.00, 'output' => 15.00],
        'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
        'gpt-4o' => ['input' => 2.50, 'output' => 10.00],
        'claude-3-5-haiku' => ['input' => 0.80, 'output' => 4.00],
        'claude-3-5-sonnet' => ['input' => 3.00, 'output' => 15.00],
        'claude-sonnet' => ['input' => 3.00, 'output' => 15.00],
        'gemini-1.5-flash' => ['input' => 0.075, 'output' => 0.30],
        'gemini-1.5-pro' => ['input' => 1.25, 'output' => 5.00],
        'ollama' => ['input' => 0.0, 'output' => 0.0],
    ],
];
