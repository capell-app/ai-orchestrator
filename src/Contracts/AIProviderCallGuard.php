<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Contracts;

use Capell\AIOrchestrator\Data\Ai\ProviderCallDenialData;

/**
 * Checked immediately before a request leaves for the AI provider, for every caller,
 * including those that do not go through a registered capability.
 */
interface AIProviderCallGuard
{
    /**
     * Returns a translatable denial, a literal message, or null to allow the call.
     */
    public function denialFor(string $model, int|string|null $userId): ProviderCallDenialData|string|null;
}
