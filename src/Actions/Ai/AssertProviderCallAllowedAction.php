<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions\Ai;

use Capell\AIOrchestrator\Data\Ai\ProviderCallDenialData;
use Capell\AIOrchestrator\Exceptions\AIOrchestratorPolicyGuardrailException;
use Capell\AIOrchestrator\Support\AIOrchestratorPolicyGuardrailRegistry;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static void run(string $model, int|string|null $userId) */
final readonly class AssertProviderCallAllowedAction
{
    use AsFake;
    use AsObject;

    public function __construct(private AIOrchestratorPolicyGuardrailRegistry $registry) {}

    public function handle(string $model, int|string|null $userId): void
    {
        foreach ($this->registry->providerCallGuards() as $guard) {
            $denial = $guard->denialFor($model, $userId);

            if ($denial instanceof ProviderCallDenialData) {
                throw new AIOrchestratorPolicyGuardrailException($denial->message(), denial: $denial);
            }

            if ($denial !== null) {
                throw new AIOrchestratorPolicyGuardrailException($denial);
            }
        }
    }
}
