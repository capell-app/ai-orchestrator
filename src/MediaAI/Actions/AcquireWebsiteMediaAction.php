<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Data\Ai\UsableVersionAttachmentData;
use Capell\AIOrchestrator\Enums\Ai\ExecutionValidity;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\AIOrchestrator\Exceptions\AiContractRefusedException;
use Capell\MediaAI\Contracts\WebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Contracts\WebsiteMediaAssetRepository;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaAcquisitionResultData;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaAssetReceiptData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaResultData;
use Capell\MediaAI\Enums\WebsiteMediaAcquisition;
use Capell\MediaAI\Enums\WebsiteMediaContractRefusal;
use DateTimeImmutable;
use Throwable;

final readonly class AcquireWebsiteMediaAction
{
    public function __construct(
        private WebsiteMediaAcquisitionProvider $provider,
        private WebsiteMediaAssetRepository $repository,
        private WebsiteMediaProviderAttestationVerifier $attestationVerifier,
    ) {}

    public function handle(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, string $immutableVersionIdentity, string $publishingOperationIdentity, DateTimeImmutable $now): WebsiteMediaAcquisitionResultData
    {
        if (! $this->provider->available()) {
            return $this->refused($request, WebsiteMediaContractRefusal::ProviderUnavailable, RetryClassification::Retryable);
        }

        if (! $this->repository->available($now)) {
            return $this->refused($request, WebsiteMediaContractRefusal::ReleaseAuthorityUnavailable, RetryClassification::Terminal);
        }

        try {
            $authorization->assertUsable($authorization->operationIdentity, $authorization->stageIdentity, $authorization->fencingToken, $now);
        } catch (AiContractRefusedException) {
            return $this->refused($request, WebsiteMediaContractRefusal::IdentityMismatch, RetryClassification::Terminal);
        }

        if (! hash_equals($request->digest(), $authorization->requestDigest)) {
            return $this->refused($request, WebsiteMediaContractRefusal::IdentityMismatch, RetryClassification::Terminal);
        }

        try {
            $providerResponse = $this->provider->acquire($request, $authorization, $now);
        } catch (Throwable) {
            return $this->refused($request, WebsiteMediaContractRefusal::ProviderUnavailable, RetryClassification::Retryable);
        }

        $execution = $providerResponse->execution;
        if ($execution->validity !== ExecutionValidity::Validated) {
            $result = BuildWebsiteMediaResultAction::run($request, $authorization, $execution, [], null, $now, $this->attestationVerifier);

            return new WebsiteMediaAcquisitionResultData($result, $execution, []);
        }

        try {
            $execution->usage?->assertWithin($authorization);
        } catch (AiContractRefusedException) {
            return $this->refused($request, WebsiteMediaContractRefusal::InvalidExecution, RetryClassification::Terminal, $execution);
        }

        try {
            $attachment = UsableVersionAttachmentData::fromValidatedExecution($execution, $immutableVersionIdentity, $publishingOperationIdentity);
        } catch (Throwable) {
            return $this->refused($request, WebsiteMediaContractRefusal::ReleaseAuthorityUnavailable, RetryClassification::Terminal, $execution);
        }

        if ($execution->providerCallIdentity !== $authorization->providerCallIdempotencyKey
            || $execution->validatedOutputIdentity !== $authorization->validatedOutputIdentity
            || ! $attachment->matches($execution)
            || $providerResponse->assets === [] || count($providerResponse->assets) > $request->maxAssets) {
            return $this->refused($request, WebsiteMediaContractRefusal::IdentityMismatch, RetryClassification::Terminal, $execution);
        }

        foreach ($providerResponse->assets as $asset) {
            if (! in_array($asset->mimeType, $request->acceptedMimeTypes, true)
                || $asset->sizeBytes() > $request->maxAssetBytes
                || $asset->locale !== $request->locale
                || $asset->jurisdiction !== $request->jurisdiction
                || $asset->licencePolicy === null
                || $asset->providerAttestation === null
                || ! $this->attestationVerifier->verify($request, $authorization, $asset, $now)
                || ($request->acquisition === WebsiteMediaAcquisition::Select && $asset->provenanceIdentity !== $request->sourceAssetIdentity)) {
                return $this->refused($request, WebsiteMediaContractRefusal::InvalidAssetEvidence, RetryClassification::Terminal, $execution);
            }
        }

        $receipts = [];
        try {
            foreach ($providerResponse->assets as $asset) {
                $receipts[] = $this->repository->persist($request, $authorization, $execution, $asset, $now);
            }
        } catch (Throwable) {
            return $this->refused($request, WebsiteMediaContractRefusal::InvalidAssetEvidence, RetryClassification::Terminal, $execution);
        }

        foreach ($receipts as $receipt) {
            if (! $this->repository->verify($receipt, $now)) {
                return $this->refused($request, WebsiteMediaContractRefusal::InvalidAssetEvidence, RetryClassification::Terminal, $execution);
            }
        }

        $result = BuildWebsiteMediaResultAction::run($request, $authorization, $execution, array_map(static fn (WebsiteMediaAssetReceiptData $receipt): WebsiteMediaAssetEvidenceData => $receipt->asset, $receipts), $attachment, $now, $this->attestationVerifier);

        return new WebsiteMediaAcquisitionResultData($result, $execution, $result->validated ? $receipts : []);
    }

    private function refused(WebsiteMediaRequestData $request, WebsiteMediaContractRefusal $refusal, RetryClassification $retry, ?ProviderExecutionResultData $execution = null): WebsiteMediaAcquisitionResultData
    {
        return new WebsiteMediaAcquisitionResultData(new WebsiteMediaResultData(false, $refusal, $retry, $request->digest(), $execution?->providerCallIdentity, $execution?->digest(), [], null), $execution, []);
    }
}
