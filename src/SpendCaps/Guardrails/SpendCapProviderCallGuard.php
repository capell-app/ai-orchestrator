<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Guardrails;

use Capell\AIOrchestrator\Contracts\AIProviderCallGuard;
use Capell\AIOrchestrator\Data\Ai\ProviderCallDenialData;
use Capell\AiSpendCaps\Support\SpendCapChecker;
use Override;

/**
 * Applies the same limits to features that call the AI provider directly instead of
 * going through a registered capability, such as the AI Creator and content briefs.
 */
final readonly class SpendCapProviderCallGuard implements AIProviderCallGuard
{
    public function __construct(private SpendCapChecker $checker) {}

    #[Override]
    public function denialFor(string $model, int|string|null $userId): ?ProviderCallDenialData
    {
        return $this->checker->providerCallDenial($userId);
    }
}
