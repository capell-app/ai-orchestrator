<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Guardrails;

use Capell\AIOrchestrator\Contracts\AIOrchestratorPolicyGuardrail;
use Capell\AIOrchestrator\Data\AIOrchestratorCapabilityData;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AiSpendCaps\Support\SpendCapChecker;
use Override;

/**
 * Refuses an AI run once the monthly budget or the person's daily limit is used up.
 * Runs started by the system itself (no acting user) count towards the monthly budget only.
 */
final class SpendCapPolicyGuardrail implements AIOrchestratorPolicyGuardrail
{
    private ?string $denial = null;

    public function __construct(private readonly SpendCapChecker $checker) {}

    #[Override]
    public function allows(AIOrchestratorRunData $run, AIOrchestratorCapabilityData $capability): bool
    {
        $userId = $run->actor?->getAuthIdentifier();
        $this->denial = $this->checker->denial(is_int($userId) || is_string($userId) ? $userId : null);

        return $this->denial === null;
    }

    #[Override]
    public function denialMessage(AIOrchestratorRunData $run, AIOrchestratorCapabilityData $capability): string
    {
        return $this->denial ?? (string) __('capell-ai-orchestrator::spend-caps.denied_monthly_budget');
    }
}
