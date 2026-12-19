<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\AIOrchestrator\Data\Ai\UsableVersionAttachmentData;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\MediaAI\Enums\WebsiteMediaContractRefusal;
use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use InvalidArgumentException;

final readonly class WebsiteMediaResultData extends CanonicalWebsiteMediaContract
{
    /** @param list<WebsiteMediaAssetEvidenceData> $assets */
    public function __construct(
        public bool $validated,
        public WebsiteMediaContractRefusal $refusal,
        public RetryClassification $retryClassification,
        public string $requestDigest,
        public ?string $providerCallIdentity,
        public ?string $providerExecutionDigest,
        public array $assets,
        public ?UsableVersionAttachmentData $attachment,
    ) {
        self::digestValue($requestDigest, 'request_digest');

        if ($validated) {
            if ($refusal !== WebsiteMediaContractRefusal::None || $retryClassification !== RetryClassification::NotApplicable || $providerCallIdentity === null || $providerExecutionDigest === null || $assets === [] || ! $attachment instanceof UsableVersionAttachmentData) {
                throw new InvalidArgumentException('Validated website media evidence requires complete execution, asset, and attachment evidence.');
            }

            self::nonEmpty($providerCallIdentity, 'provider_call_identity');
            self::digestValue($providerExecutionDigest, 'provider_execution_digest');

            return;
        }

        if ($refusal === WebsiteMediaContractRefusal::None || $retryClassification === RetryClassification::NotApplicable || $assets !== [] || $attachment instanceof UsableVersionAttachmentData) {
            throw new InvalidArgumentException('Refused website media evidence must contain a classified refusal without assets or attachment.');
        }
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return ['assets' => array_map(static fn (WebsiteMediaAssetEvidenceData $asset): array => $asset->toCanonicalArray(), $this->assets), 'attachment' => $this->attachment?->toCanonicalArray(), 'provider_call_identity' => $this->providerCallIdentity, 'provider_execution_digest' => $this->providerExecutionDigest, 'refusal' => $this->refusal->value, 'request_digest' => $this->requestDigest, 'retry_classification' => $this->retryClassification->value, 'schema_version' => 2, 'validated' => $this->validated];
    }
}
