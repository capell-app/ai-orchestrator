<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\MediaAI\Contracts\WebsiteMediaAssetRepository;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaAssetReceiptData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use DateTimeImmutable;
use LogicException;

final class UnavailableWebsiteMediaAssetRepository implements WebsiteMediaAssetRepository
{
    public function available(?DateTimeImmutable $now = null): bool
    {
        return false;
    }

    public function persist(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, ProviderExecutionResultData $execution, WebsiteMediaAssetCandidateData $asset, DateTimeImmutable $now): WebsiteMediaAssetReceiptData
    {
        throw new LogicException('No immutable Website Media asset repository is configured.');
    }

    public function verify(WebsiteMediaAssetReceiptData $receipt, DateTimeImmutable $now): bool
    {
        return false;
    }

    public function load(string $receiptReference, WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, WebsiteMediaProviderAttestationVerifier $attestationVerifier, DateTimeImmutable $now): ?WebsiteMediaAssetReceiptData
    {
        return null;
    }
}
