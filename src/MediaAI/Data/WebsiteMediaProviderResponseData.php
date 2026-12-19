<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Enums\Ai\ExecutionValidity;
use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use InvalidArgumentException;

final readonly class WebsiteMediaProviderResponseData extends CanonicalWebsiteMediaContract
{
    /** @param list<WebsiteMediaAssetCandidateData> $assets */
    public function __construct(
        public ProviderExecutionResultData $execution,
        public array $assets,
    ) {
        foreach ($assets as $asset) {
            if (! $asset instanceof WebsiteMediaAssetCandidateData) {
                throw new InvalidArgumentException('Website media provider assets must be typed candidates.');
            }
        }

        if ($execution->validity !== ExecutionValidity::Validated) {
            if ($assets !== []) {
                throw new InvalidArgumentException('A refused provider execution may not expose asset bytes.');
            }

            return;
        }

        if ($assets === [] || ! is_string($execution->output) || ! is_string($execution->validatedOutputDigest)
            || ! hash_equals($this->canonicalAssetManifest(), $execution->output)
            || ! hash_equals(hash('sha256', $execution->output), $execution->validatedOutputDigest)) {
            throw new InvalidArgumentException('Validated provider execution must bind the exact ordered asset manifest.');
        }
    }

    public function canonicalAssetManifest(): string
    {
        return self::canonicalArrayJson(['assets' => array_map(static fn (WebsiteMediaAssetCandidateData $asset): array => $asset->toCanonicalArray(), $this->assets), 'schema_version' => 2]);
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return ['assets' => array_map(static fn (WebsiteMediaAssetCandidateData $asset): array => $asset->toCanonicalArray(), $this->assets), 'execution' => $this->execution->toCanonicalArray(), 'schema_version' => 2];
    }
}
