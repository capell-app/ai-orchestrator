<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Exceptions;

use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;
use Throwable;

/**
 * Thrown when the OpenAI API circuit breaker is open and requests are blocked.
 */
class OpenAICircuitBreakerOpenException extends RuntimeException implements TellsPeopleWhy
{
    public function __construct(string $message = 'OpenAI API circuit breaker is open', int $code = 0, ?Throwable $previous = null)
    {
        parent::__construct($message, $code, $previous);
    }

    public function whyForPeople(): string
    {
        return (string) __('capell-ai-orchestrator::package.provider_paused');
    }
}
