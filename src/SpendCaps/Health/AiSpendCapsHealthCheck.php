<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Health;

use Capell\AIOrchestrator\Support\AIOrchestratorPolicyGuardrailRegistry;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Support\TableName;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Override;

final class AiSpendCapsHealthCheck implements ChecksExtensionHealth
{
    private const string GUARD_KEY = 'spend-caps';

    #[Override]
    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /** @return Collection<int, DoctorCheckResultData> */
    public static function runDiagnostics(): Collection
    {
        $registry = resolve(AIOrchestratorPolicyGuardrailRegistry::class);
        $guardrail = array_key_exists(self::GUARD_KEY, $registry->guardrails());
        $providerGuard = array_key_exists(self::GUARD_KEY, $registry->providerCallGuards());
        $history = Schema::hasTable(TableName::resolve('ai_generation_histories'));

        $passed = $guardrail && $providerGuard && $history;

        return collect([new DoctorCheckResultData(
            label: (string) __('capell-ai-orchestrator::spend-caps.health_label'),
            passed: $passed,
            message: $passed
                ? (string) __('capell-ai-orchestrator::spend-caps.health_passed')
                : (string) __('capell-ai-orchestrator::spend-caps.health_failed'),
            remediation: $passed ? null : (string) __('capell-ai-orchestrator::spend-caps.health_remediation'),
            id: 'ai-spend-caps.package-health',
            evidence: [
                'policyGuardrail' => $guardrail,
                'providerCallGuard' => $providerGuard,
                'historyTable' => $history,
            ],
        )]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }
}
