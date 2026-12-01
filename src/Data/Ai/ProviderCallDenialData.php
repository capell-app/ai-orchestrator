<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Data\Ai;

final readonly class ProviderCallDenialData
{
    /** @param array<string, string|int|float> $parameters */
    public function __construct(
        public string $translationKey,
        public array $parameters = [],
    ) {}

    public function message(): string
    {
        return (string) __($this->translationKey, $this->parameters);
    }
}
