<?php

declare(strict_types=1);

namespace Capell\MediaAI\Contracts;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use DateTimeImmutable;

interface WebsiteMediaProviderAttestationVerifier
{
    public function verify(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, WebsiteMediaAssetCandidateData|WebsiteMediaAssetEvidenceData $asset, DateTimeImmutable $now): bool;
}
