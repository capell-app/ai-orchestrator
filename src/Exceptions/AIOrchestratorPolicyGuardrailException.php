<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Exceptions;

use Capell\AIOrchestrator\Data\Ai\ProviderCallDenialData;
use RuntimeException;
use Throwable;

class AIOrchestratorPolicyGuardrailException extends RuntimeException
{
    public function __construct(
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
        public readonly ?ProviderCallDenialData $denial = null,
    ) {
        parent::__construct($message, $code, $previous);
    }
}
