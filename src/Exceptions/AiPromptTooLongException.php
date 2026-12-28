<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Exceptions;

use RuntimeException;

/**
 * The request is longer than this site sends to an AI provider. It is refused before anything is sent or paid for,
 * because a cut request gives an answer about part of the text. The message is shown to the person who asked.
 */
final class AiPromptTooLongException extends RuntimeException
{
    public function __construct(public readonly int $length, public readonly int $limit)
    {
        parent::__construct((string) __('capell-ai-orchestrator::package.prompt_too_long', [
            'length' => number_format($length),
            'limit' => number_format($limit),
        ]));
    }
}
