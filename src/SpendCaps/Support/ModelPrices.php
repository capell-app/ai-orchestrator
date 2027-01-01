<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Support;

use Capell\AIOrchestrator\Actions\ResolveAIOrchestratorRuntimeSettingsAction;

/**
 * Turns token counts into an estimated cost from the configured price list.
 */
final readonly class ModelPrices
{
    /** @param array<string, array{input?: float|int, output?: float|int}> $prices */
    public function __construct(private array $prices) {}

    public static function fromConfig(): self
    {
        $prices = config('capell-ai-spend-caps.prices', []);

        /** @var array<string, array{input?: float|int, output?: float|int}> $typed */
        $typed = is_array($prices) ? $prices : [];

        $ownServerModels = config('capell-ai-spend-caps.own_server_models', []);

        if (is_array($ownServerModels) && (ResolveAIOrchestratorRuntimeSettingsAction::run()->provider['provider'] ?? null) === 'ollama') {
            foreach (array_filter($ownServerModels, is_string(...)) as $prefix) {
                $typed[$prefix] ??= ['input' => 0.0, 'output' => 0.0];
            }
        }

        return new self($typed);
    }

    public function estimate(?string $model, int $promptTokens, int $completionTokens, int $totalTokens = 0): float
    {
        $price = $this->priceFor($model);

        // Some rows only record a total; price the untracked remainder at the output rate so it is never free.
        $completionTokens += max(0, $totalTokens - $promptTokens - $completionTokens);

        return ($promptTokens / 1_000_000 * (float) ($price['input'] ?? 0))
            + ($completionTokens / 1_000_000 * (float) ($price['output'] ?? 0));
    }

    /** @return array{input?: float|int, output?: float|int} */
    private function priceFor(?string $model): array
    {
        $model = strtolower((string) $model);
        $best = null;

        foreach ($this->prices as $prefix => $price) {
            if ($prefix === 'default' || $model === '' || ! str_starts_with($model, strtolower($prefix))) {
                continue;
            }

            if ($best === null || strlen($prefix) > strlen($best)) {
                $best = $prefix;
            }
        }

        return $this->prices[$best ?? 'default'] ?? [];
    }
}
