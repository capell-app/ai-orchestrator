<?php

declare(strict_types=1);

namespace Capell\MediaAI\Contracts;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaAssetReceiptData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use DateTimeImmutable;

interface WebsiteMediaAssetRepository
{
    public function available(?DateTimeImmutable $now = null): bool;

    public function persist(
        WebsiteMediaRequestData $request,
        ProviderCallAuthorizationData $authorization,
        ProviderExecutionResultData $execution,
        WebsiteMediaAssetCandidateData $asset,
        DateTimeImmutable $now,
    ): WebsiteMediaAssetReceiptData;

    public function verify(WebsiteMediaAssetReceiptData $receipt, DateTimeImmutable $now): bool;

    public function load(string $receiptReference, WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, WebsiteMediaProviderAttestationVerifier $attestationVerifier, DateTimeImmutable $now): ?WebsiteMediaAssetReceiptData;
}
