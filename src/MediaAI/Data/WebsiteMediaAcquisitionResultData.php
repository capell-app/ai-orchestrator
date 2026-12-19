<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Enums\Ai\ExecutionValidity;
use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use InvalidArgumentException;

final readonly class WebsiteMediaAcquisitionResultData extends CanonicalWebsiteMediaContract
{
    /** @param list<WebsiteMediaAssetReceiptData> $receipts */
    public function __construct(
        public WebsiteMediaResultData $result,
        public ?ProviderExecutionResultData $execution,
        public array $receipts,
    ) {
        if ($result->validated !== ($receipts !== []) || count($result->assets) !== count($receipts)) {
            throw new InvalidArgumentException('Website media acquisition receipts must exactly match the validated result.');
        }

        foreach ($receipts as $index => $receipt) {
            if (! $receipt instanceof WebsiteMediaAssetReceiptData || $result->assets[$index]->canonicalJson() !== $receipt->asset->canonicalJson()) {
                throw new InvalidArgumentException('Website media acquisition receipt evidence is incomplete or reordered.');
            }
        }

        if ($result->validated && ($execution?->validity !== ExecutionValidity::Validated || ! hash_equals((string) $result->providerExecutionDigest, $execution->digest()))) {
            throw new InvalidArgumentException('Validated website media acquisition requires its exact provider execution evidence.');
        }

        if ($execution instanceof ProviderExecutionResultData && $result->providerCallIdentity !== $execution->providerCallIdentity) {
            throw new InvalidArgumentException('Website media acquisition execution identity does not match its result.');
        }
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return ['execution' => $this->execution?->toCanonicalArray(), 'receipts' => array_map(static fn (WebsiteMediaAssetReceiptData $receipt): array => $receipt->toCanonicalArray(), $this->receipts), 'result' => $this->result->toCanonicalArray(), 'schema_version' => 2];
    }
}
