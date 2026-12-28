<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Actions\RegisterAIOrchestratorModuleAction;
use Capell\AIOrchestrator\Actions\RunAIOrchestratorCapabilityAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AIOrchestrator\Enums\AIOrchestratorRunStatus;
use Capell\AIOrchestrator\Events\AIOrchestratorCapabilityRunRecorded;
use Capell\AIOrchestrator\Exceptions\AIOrchestratorPolicyGuardrailException;
use Capell\AIOrchestrator\Support\AIOrchestratorPolicyGuardrailRegistry;
use Capell\AIOrchestrator\Tests\Fixtures\Autoload\AIOrchestratorActorFixture;
use Capell\AIOrchestrator\Tests\Fixtures\Autoload\AIOrchestratorModuleFixture;
use Capell\AIOrchestrator\Tests\Fixtures\Autoload\AIOrchestratorPolicyGuardrailFixture;
use Capell\AIOrchestrator\Tests\Fixtures\Autoload\FailingAIOrchestratorRunActionFixture;
use Capell\AIOrchestrator\Tests\Fixtures\Autoload\NotRunnableAIOrchestratorActionFixture;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;

it('runs a capability through the registered package action', function (): void {
    Event::fake([AIOrchestratorCapabilityRunRecorded::class]);

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'run-module',
        capabilityKey: 'run-capability',
    ));

    $result = RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'run-module',
        capabilityKey: 'run-capability',
        prompt: 'Create a sidebar layout',
        context: ['page' => 'home'],
        internal: true,
    ));

    expect($result)->toBe([
        'prompt' => 'Create a sidebar layout',
        'page' => 'home',
    ]);

    Event::assertDispatched(
        AIOrchestratorCapabilityRunRecorded::class,
        fn (AIOrchestratorCapabilityRunRecorded $event): bool => $event->run->moduleKey === 'run-module'
            && $event->run->capabilityKey === 'run-capability'
            && $event->capability->key === 'run-capability'
            && $event->status === AIOrchestratorRunStatus::Succeeded
            && $event->result === $result
            && $event->exception === null,
    );
});

it('records a failed capability run before rethrowing the exception', function (): void {
    Event::fake([AIOrchestratorCapabilityRunRecorded::class]);

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'failing-run-module',
        capabilityKey: 'failing-run-capability',
        actionClass: FailingAIOrchestratorRunActionFixture::class,
    ));

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'failing-run-module',
        capabilityKey: 'failing-run-capability',
        prompt: 'Create a sidebar layout',
        internal: true,
    )))->toThrow(RuntimeException::class, 'The AI Orchestrator fixture failed for failing-run-capability.');

    Event::assertDispatched(
        AIOrchestratorCapabilityRunRecorded::class,
        fn (AIOrchestratorCapabilityRunRecorded $event): bool => $event->run->moduleKey === 'failing-run-module'
            && $event->run->capabilityKey === 'failing-run-capability'
            && $event->capability->key === 'failing-run-capability'
            && $event->status === AIOrchestratorRunStatus::Failed
            && $event->result === null
            && $event->exception instanceof RuntimeException,
    );
});

it('authorizes required capability abilities before execution', function (): void {
    Gate::define(
        'ai-orchestrator.run-safe-capability',
        fn (AIOrchestratorActorFixture $actor, AIOrchestratorRunData $run): bool => ($run->context['allowed'] ?? false) === true,
    );

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'authorized-module',
        capabilityKey: 'authorized-capability',
        requiredAbility: 'ai-orchestrator.run-safe-capability',
    ));

    $result = RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'authorized-module',
        capabilityKey: 'authorized-capability',
        prompt: 'Create a sidebar layout',
        context: ['page' => 'home', 'allowed' => true],
        actor: new AIOrchestratorActorFixture,
    ));

    expect($result)->toBe([
        'prompt' => 'Create a sidebar layout',
        'page' => 'home',
    ]);
});

it('rejects capabilities that require an actor when none is provided', function (): void {
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'missing-actor-module',
        capabilityKey: 'missing-actor-capability',
        requiredAbility: 'ai-orchestrator.run-safe-capability',
    ));

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'missing-actor-module',
        capabilityKey: 'missing-actor-capability',
        prompt: 'Create a sidebar layout',
    )))->toThrow(
        AuthorizationException::class,
        (string) __('capell-ai-orchestrator::package.capability_requires_user', ['capability' => 'Test capability']),
    );
});

it('skips the ability check for an explicitly internal run with no actor', function (): void {
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'internal-module',
        capabilityKey: 'internal-capability',
        requiredAbility: 'ai-orchestrator.run-safe-capability',
    ));

    $result = RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'internal-module',
        capabilityKey: 'internal-capability',
        prompt: 'Scan',
        context: ['page' => 'home'],
        internal: true,
    ));

    expect($result)->toBe(['prompt' => 'Scan', 'page' => 'home']);
});

it('still checks the ability when an internal run names an acting user', function (): void {
    Gate::define('ai-orchestrator.run-internal-actor', fn (AIOrchestratorActorFixture $actor): bool => false);

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'internal-actor-module',
        capabilityKey: 'internal-actor-capability',
        requiredAbility: 'ai-orchestrator.run-internal-actor',
    ));

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'internal-actor-module',
        capabilityKey: 'internal-actor-capability',
        prompt: 'Scan',
        context: ['page' => 'home'],
        actor: new AIOrchestratorActorFixture,
        internal: true,
    )))->toThrow(AuthorizationException::class);
});

it('refuses a capability that does not say which ability it needs, except for an internal run with no actor', function (): void {
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'open-module',
        capabilityKey: 'open-capability',
    ));
    $run = static fn (?AIOrchestratorActorFixture $actor, bool $internal): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'open-module',
        capabilityKey: 'open-capability',
        prompt: 'Hello',
        context: ['page' => 'home'],
        actor: $actor,
        internal: $internal,
    ));
    $refusal = (string) __('capell-ai-orchestrator::package.capability_ability_not_stated', ['capability' => 'Test capability']);

    expect(fn (): mixed => $run(null, false))->toThrow(AuthorizationException::class, $refusal)
        ->and(fn (): mixed => $run(new AIOrchestratorActorFixture, false))->toThrow(AuthorizationException::class, $refusal)
        ->and(fn (): mixed => $run(new AIOrchestratorActorFixture, true))->toThrow(AuthorizationException::class, $refusal)
        ->and($run(null, true))->toBe(['prompt' => 'Hello', 'page' => 'home']);
});

it('rejects capabilities when the actor lacks the required ability before execution', function (): void {
    Gate::define(
        'ai-orchestrator.run-denied-capability',
        fn (AIOrchestratorActorFixture $actor, AIOrchestratorRunData $run): bool => false,
    );
    Event::fake([AIOrchestratorCapabilityRunRecorded::class]);

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'denied-module',
        capabilityKey: 'denied-capability',
        requiredAbility: 'ai-orchestrator.run-denied-capability',
    ));

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'denied-module',
        capabilityKey: 'denied-capability',
        prompt: 'Create a sidebar layout',
        context: ['page' => 'home'],
        actor: new AIOrchestratorActorFixture,
    )))->toThrow(
        AuthorizationException::class,
        (string) __('capell-ai-orchestrator::package.capability_not_permitted', ['capability' => 'Test capability']),
    );

    Event::assertNotDispatched(AIOrchestratorCapabilityRunRecorded::class);
});

it('runs policy guardrails before capability execution', function (): void {
    resolve(AIOrchestratorPolicyGuardrailRegistry::class)->register(
        'fixture-policy',
        new AIOrchestratorPolicyGuardrailFixture,
    );

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'guardrail-allowed-module',
        capabilityKey: 'guardrail-allowed-capability',
    ));

    $result = RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'guardrail-allowed-module',
        capabilityKey: 'guardrail-allowed-capability',
        prompt: 'Create a sidebar layout',
        context: ['page' => 'home', 'guardrail_allowed' => true],
        internal: true,
    ));

    expect($result)->toBe([
        'prompt' => 'Create a sidebar layout',
        'page' => 'home',
    ]);
});

it('rejects a capability before execution when a policy guardrail denies it', function (): void {
    Event::fake([AIOrchestratorCapabilityRunRecorded::class]);

    resolve(AIOrchestratorPolicyGuardrailRegistry::class)->register(
        'fixture-policy',
        new AIOrchestratorPolicyGuardrailFixture,
    );

    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'guardrail-denied-module',
        capabilityKey: 'guardrail-denied-capability',
    ));

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'guardrail-denied-module',
        capabilityKey: 'guardrail-denied-capability',
        prompt: 'Create a sidebar layout',
        context: ['page' => 'home', 'guardrail_allowed' => false],
        internal: true,
    )))->toThrow(
        AIOrchestratorPolicyGuardrailException::class,
        'Policy guardrail denied [guardrail-denied-module:guardrail-denied-capability].',
    );

    Event::assertNotDispatched(AIOrchestratorCapabilityRunRecorded::class);
});

it('rejects duplicate policy guardrail keys', function (): void {
    $registry = resolve(AIOrchestratorPolicyGuardrailRegistry::class);

    $registry->register('fixture-policy', new AIOrchestratorPolicyGuardrailFixture);

    expect(function () use ($registry): void {
        $registry->register('fixture-policy', new AIOrchestratorPolicyGuardrailFixture);
    })
        ->toThrow(InvalidArgumentException::class, 'AIOrchestrator policy guardrail [fixture-policy] is already registered.');
});

it('throws when a capability action class does not exist', function (): void {
    $missingActionClass = 'Capell\\AIOrchestrator\\Tests\\Fixtures\\Autoload\\MissingAIOrchestratorActionFixture';

    expect(function () use ($missingActionClass): void {
        RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
            moduleKey: 'missing-action-module',
            capabilityKey: 'missing-action-capability',
            actionClass: $missingActionClass,
        ));
    })->toThrow(
        RuntimeException::class,
        'The configured AI Orchestrator action fixture does not exist.',
    );
});

it('throws when a capability action class has no run method', function (): void {
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'not-runnable-action-module',
        capabilityKey: 'not-runnable-action-capability',
        actionClass: NotRunnableAIOrchestratorActionFixture::class,
    ));

    expect(fn (): mixed => RunAIOrchestratorCapabilityAction::run(new AIOrchestratorRunData(
        moduleKey: 'not-runnable-action-module',
        capabilityKey: 'not-runnable-action-capability',
        prompt: 'Create a sidebar layout',
        internal: true,
    )))->toThrow(
        RuntimeException::class,
        'AIOrchestrator capability [not-runnable-action-module:not-runnable-action-capability] action [' . NotRunnableAIOrchestratorActionFixture::class . '] is not runnable.',
    );
});
