<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Support\AIOrchestratorPolicyGuardrailRegistry;
use Capell\AiSpendCaps\Health\AiSpendCapsHealthCheck;

it('passes when the guardrails are registered and the usage history exists', function (): void {
    $result = AiSpendCapsHealthCheck::runDiagnostics()->sole();

    expect(AiSpendCapsHealthCheck::passed())->toBeTrue()
        ->and($result->id)->toBe('ai-spend-caps.package-health')
        ->and($result->evidence)->toBe([
            'policyGuardrail' => true,
            'providerCallGuard' => true,
            'historyTable' => true,
        ]);
});

it('fails when AI Orchestrator has no spend guardrails registered', function (): void {
    app()->instance(AIOrchestratorPolicyGuardrailRegistry::class, new AIOrchestratorPolicyGuardrailRegistry);

    $result = AiSpendCapsHealthCheck::runDiagnostics()->sole();

    expect(AiSpendCapsHealthCheck::passed())->toBeFalse()
        ->and($result->evidence['policyGuardrail'])->toBeFalse()
        ->and($result->evidence['providerCallGuard'])->toBeFalse();
});
