<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Data\Ai\UsableVersionAttachmentData;
use Capell\AIOrchestrator\Enums\Ai\ExecutionValidity;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\AIOrchestrator\Exceptions\AiContractRefusedException;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaResultData;
use Capell\MediaAI\Enums\WebsiteMediaAcquisition;
use Capell\MediaAI\Enums\WebsiteMediaContractRefusal;
use Capell\MediaAI\Enums\WebsiteMediaModerationVerdict;
use DateTimeImmutable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/** @method static WebsiteMediaResultData run(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, ?ProviderExecutionResultData $execution, list<WebsiteMediaAssetEvidenceData> $assets, ?UsableVersionAttachmentData $attachment, DateTimeImmutable $now, WebsiteMediaProviderAttestationVerifier $attestationVerifier, bool $providerAvailable = true, bool $releaseAuthorityAvailable = true) */
final class BuildWebsiteMediaResultAction
{
    use AsFake;
    use AsObject;

    /** @param list<WebsiteMediaAssetEvidenceData> $assets */
    public function handle(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, ?ProviderExecutionResultData $execution, array $assets, ?UsableVersionAttachmentData $attachment, DateTimeImmutable $now, WebsiteMediaProviderAttestationVerifier $attestationVerifier, bool $providerAvailable = true, bool $releaseAuthorityAvailable = true): WebsiteMediaResultData
    {
        if (! $providerAvailable) {
            return $this->refused($request, WebsiteMediaContractRefusal::ProviderUnavailable, RetryClassification::Retryable);
        }

        if (! $releaseAuthorityAvailable) {
            return $this->refused($request, WebsiteMediaContractRefusal::ReleaseAuthorityUnavailable, RetryClassification::Terminal, $execution);
        }

        $authorization->assertUsable($authorization->operationIdentity, $authorization->stageIdentity, $authorization->fencingToken, $now);
        if (! hash_equals($authorization->requestDigest, $request->digest()) || ! $execution instanceof ProviderExecutionResultData || $execution->providerCallIdentity !== $authorization->providerCallIdempotencyKey) {
            return $this->refused($request, WebsiteMediaContractRefusal::IdentityMismatch, RetryClassification::Terminal, $execution);
        }

        if ($execution->validity !== ExecutionValidity::Validated) {
            return $this->refused($request, WebsiteMediaContractRefusal::InvalidExecution, $execution->retryClassification, $execution);
        }

        if ($execution->validatedOutputIdentity !== $authorization->validatedOutputIdentity
            || ! is_string($execution->output)
            || ! is_string($execution->validatedOutputDigest)
            || ! hash_equals(hash('sha256', $execution->output), $execution->validatedOutputDigest)) {
            return $this->refused($request, WebsiteMediaContractRefusal::IdentityMismatch, RetryClassification::Terminal, $execution);
        }

        try {
            $execution->usage?->assertWithin($authorization);
        } catch (AiContractRefusedException) {
            return $this->refused($request, WebsiteMediaContractRefusal::InvalidExecution, RetryClassification::Terminal, $execution);
        }

        if (! $attachment instanceof UsableVersionAttachmentData || ! $attachment->matches($execution)) {
            return $this->refused($request, WebsiteMediaContractRefusal::ReleaseAuthorityUnavailable, RetryClassification::Terminal, $execution);
        }

        if ($assets === [] || count($assets) > $request->maxAssets) {
            return $this->refused($request, WebsiteMediaContractRefusal::InvalidAssetEvidence, RetryClassification::Terminal, $execution);
        }

        foreach ($assets as $asset) {
            if (! in_array($asset->mimeType, $request->acceptedMimeTypes, true) || $asset->sizeBytes > $request->maxAssetBytes || $asset->locale !== $request->locale
                || $asset->moderationVerdict !== WebsiteMediaModerationVerdict::Approved
                || ! hash_equals($request->moderationPolicyIdentity, $asset->moderationPolicyIdentity)
                || ! hash_equals($request->moderationPolicyDigest, $asset->moderationPolicyDigest)
                || $asset->jurisdiction !== $request->jurisdiction
                || $asset->licencePolicy === null
                || ! hash_equals($asset->licenceIdentity, $asset->licencePolicy->identity)
                || ! hash_equals($asset->licenceTermsDigest, $asset->licencePolicy->termsDigest)
                || ! $asset->licencePolicy->permits($request->jurisdiction, $asset->attribution, $now)
                || $asset->providerAttestation === null
                || ! $attestationVerifier->verify($request, $authorization, $asset, $now)
                || ! hash_equals($request->licensingPolicyIdentity, $asset->providerAttestation->licensingPolicyIdentity)
                || ! hash_equals($request->licensingPolicyDigest, $asset->providerAttestation->licensingPolicyDigest)
                || ($request->acquisition === WebsiteMediaAcquisition::Generate && $asset->provenanceType !== 'provider_generated')
                || ($request->acquisition === WebsiteMediaAcquisition::Select && ($asset->provenanceType !== 'approved_source' || $asset->provenanceIdentity !== $request->sourceAssetIdentity))) {
                return $this->refused($request, WebsiteMediaContractRefusal::InvalidAssetEvidence, RetryClassification::Terminal, $execution);
            }
        }

        return new WebsiteMediaResultData(true, WebsiteMediaContractRefusal::None, RetryClassification::NotApplicable, $request->digest(), $execution->providerCallIdentity, $execution->digest(), $assets, $attachment);
    }

    private function refused(WebsiteMediaRequestData $request, WebsiteMediaContractRefusal $refusal, RetryClassification $retry, ?ProviderExecutionResultData $execution = null): WebsiteMediaResultData
    {
        return new WebsiteMediaResultData(false, $refusal, $retry, $request->digest(), $execution?->providerCallIdentity, $execution?->digest(), [], null);
    }
}
