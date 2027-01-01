<?php

declare(strict_types=1);

return [
    'currency' => 'USD',

    /*
     * Price per one million tokens, in the currency above. The longest model name prefix that
     * matches wins; "default" is used for any model that matches none. Providers change their
     * prices, so check these against your provider's price list.
     *
     * Standard prices in US dollars, read on 29 December 2026:
     * https://developers.openai.com/api/docs/pricing (requests of up to 272,000 tokens)
     * https://platform.claude.com/docs/en/about-claude/pricing (Haiku 5.5: up to 100,000 tokens)
     * https://aistudio.google.com/docs/pricing (3.6 and 3.8 Flash: the price from 1 January 2027)
     *
     * Models that are switched off keep their price, so that what was used before is still counted.
     */
    'prices' => [
        'default' => ['input' => 5.00, 'output' => 15.00],
        'gpt-6.3-astra' => ['input' => 8.00, 'output' => 40.00],
        'gpt-6.2-astra' => ['input' => 8.00, 'output' => 40.00],
        'gpt-6-astra' => ['input' => 10.00, 'output' => 50.00],
        'gpt-6.2-sol' => ['input' => 2.00, 'output' => 10.00],
        'gpt-6.1-sol' => ['input' => 2.00, 'output' => 10.00],
        'gpt-6-sol' => ['input' => 2.00, 'output' => 10.00],
        'gpt-6.1-terra' => ['input' => 1.00, 'output' => 5.00],
        'gpt-6-luna' => ['input' => 0.10, 'output' => 0.50],
        'gpt-5.6-sol' => ['input' => 5.00, 'output' => 30.00],
        'gpt-5.6-terra' => ['input' => 2.00, 'output' => 12.00],
        'gpt-5.6-luna' => ['input' => 0.20, 'output' => 1.20],
        'gpt-5.5-pro' => ['input' => 30.00, 'output' => 180.00],
        'gpt-5.5' => ['input' => 5.00, 'output' => 30.00],
        'gpt-5.4-pro' => ['input' => 30.00, 'output' => 180.00],
        'gpt-5.4-mini' => ['input' => 0.75, 'output' => 4.50],
        'gpt-5.4-nano' => ['input' => 0.20, 'output' => 1.25],
        'gpt-5.4' => ['input' => 2.50, 'output' => 15.00],
        'gpt-5.2-pro' => ['input' => 21.00, 'output' => 168.00],
        'gpt-5.2' => ['input' => 1.75, 'output' => 14.00],
        'gpt-5.1' => ['input' => 1.25, 'output' => 10.00],
        'gpt-4.1-mini' => ['input' => 0.40, 'output' => 1.60],
        'gpt-4.1' => ['input' => 2.00, 'output' => 8.00],
        'gpt-4o-mini' => ['input' => 0.15, 'output' => 0.60],
        'gpt-4o' => ['input' => 2.50, 'output' => 10.00],
        // Words in and pictures out.
        'gpt-image' => ['input' => 5.00, 'output' => 30.00],
        'claude-fable-5-2' => ['input' => 8.00, 'output' => 40.00],
        'claude-fable' => ['input' => 10.00, 'output' => 50.00],
        'claude-opus-5-6' => ['input' => 4.00, 'output' => 20.00],
        'claude-opus-5-5' => ['input' => 4.00, 'output' => 20.00],
        'claude-opus-4-1' => ['input' => 15.00, 'output' => 75.00],
        'claude-opus-4-2025' => ['input' => 15.00, 'output' => 75.00],
        'claude-opus' => ['input' => 5.00, 'output' => 25.00],
        'claude-sonnet-5' => ['input' => 2.00, 'output' => 10.00],
        'claude-haiku-5-5' => ['input' => 0.10, 'output' => 0.50],
        'claude-haiku' => ['input' => 1.00, 'output' => 5.00],
        'claude-3-5-haiku' => ['input' => 0.80, 'output' => 4.00],
        'claude-3-5-sonnet' => ['input' => 3.00, 'output' => 15.00],
        'claude-sonnet' => ['input' => 3.00, 'output' => 15.00],
        'gemini-helium' => ['input' => 1.50, 'output' => 7.50],
        'gemini-4-carbon' => ['input' => 4.00, 'output' => 20.00],
        'gemini-4-neon' => ['input' => 3.00, 'output' => 15.00],
        'gemini-4-hydrogen' => ['input' => 1.50, 'output' => 7.50],
        'gemini-3.8-flash' => ['input' => 1.50, 'output' => 7.50],
        'gemini-3.6-flash' => ['input' => 1.50, 'output' => 7.50],
        'gemini-3.5-flash-lite' => ['input' => 0.30, 'output' => 2.50],
        'gemini-3.1-flash-lite' => ['input' => 0.25, 'output' => 1.50],
        'gemini-3.1-pro' => ['input' => 2.00, 'output' => 12.00],
        'gemini-3-flash' => ['input' => 0.50, 'output' => 3.00],
        'gemini-2.5-flash-lite' => ['input' => 0.10, 'output' => 0.40],
        'gemini-1.5-flash' => ['input' => 0.075, 'output' => 0.30],
        'gemini-1.5-pro' => ['input' => 1.25, 'output' => 5.00],
        'ollama' => ['input' => 0.0, 'output' => 0.0],
    ],

    // While the site uses Ollama, these cost nothing for each request. Elsewhere the same names are sold.
    'own_server_models' => ['gemma', 'gpt-oss', 'llama', 'mistral', 'qwen'],
];
