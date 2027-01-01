<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;
use Throwable;

/**
 * The provider stopped at the output-token limit, so the answer is incomplete.
 * Asking again would pay for the same truncation, so callers must not retry it.
 * The message is shown to the person who asked.
 */
final class AiProviderOutputTruncatedException extends RuntimeException implements TellsPeopleWhy
{
    public function __construct(public readonly string $model, ?Throwable $previous = null)
    {
        parent::__construct((string) __('capell-ai-orchestrator::package.answer_cut_off'), previous: $previous);
    }

    public function whyForPeople(): string
    {
        return $this->getMessage();
    }
}
