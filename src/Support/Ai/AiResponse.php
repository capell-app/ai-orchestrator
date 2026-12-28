<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

final class AiResponse
{
    /**
     * @param  array<array-key, mixed>  $metadata
     */
    public function __construct(
        public string $content,
        public int $tokensUsed,
        public string $model,
        public float $duration,
        public array $metadata = [],
    ) {}

    /** Rebuilds a response kept by {@see self::toCacheArray()}, or null when that is not what was kept. */
    public static function fromCacheArray(mixed $cached): ?self
    {
        if (! is_array($cached)
            || ! is_string($cached['content'] ?? null)
            || ! is_int($cached['tokens_used'] ?? null)
            || ! is_string($cached['model'] ?? null)
            || ! is_float($cached['duration'] ?? null)
            || ! is_array($cached['metadata'] ?? null)
        ) {
            return null;
        }

        return new self($cached['content'], $cached['tokens_used'], $cached['model'], $cached['duration'], $cached['metadata']);
    }

    /** @return array{content: string, tokens_used: int, model: string, duration: float, metadata: array<array-key, mixed>} */
    public function toCacheArray(): array
    {
        return [
            'content' => $this->content,
            'tokens_used' => $this->tokensUsed,
            'model' => $this->model,
            'duration' => $this->duration,
            'metadata' => $this->metadata,
        ];
    }
}
