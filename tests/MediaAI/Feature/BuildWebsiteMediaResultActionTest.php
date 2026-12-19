<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Data\Ai\MeasuredUsageData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAllowanceData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Data\Ai\UsableVersionAttachmentData;
use Capell\MediaAI\Actions\BuildWebsiteMediaResultAction;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaLicencePolicyData;
use Capell\MediaAI\Data\WebsiteMediaProviderAttestationData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Enums\WebsiteMediaAcquisition;
use Capell\MediaAI\Enums\WebsiteMediaContractRefusal;
use Capell\MediaAI\Enums\WebsiteMediaModerationVerdict;
use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use Carbon\CarbonImmutable;

function websiteMediaRequest(): WebsiteMediaRequestData
{
    return new WebsiteMediaRequestData(
        requestIdentity: 'media-request-1',
        acquisition: WebsiteMediaAcquisition::Generate,
        purpose: 'A quiet editorial photograph of an independent bookshop.',
        sourceAssetIdentity: null,
        acceptedMimeTypes: ['image/jpeg', 'image/webp'],
        maxAssets: 1,
        maxAssetBytes: 5_000_000,
        locale: 'en-GB',
        licensingPolicyIdentity: 'website-commercial-v1',
        licensingPolicyDigest: hash('sha256', 'website-commercial-v1'),
        moderationPolicyIdentity: 'media-safety-v1',
        moderationPolicyDigest: hash('sha256', 'media-safety-v1'),
        jurisdiction: 'GB',
    );
}

function websiteMediaAuthorization(WebsiteMediaRequestData $request): ProviderCallAuthorizationData
{
    return new ProviderCallAuthorizationData(
        reservationReference: 'reservation-1',
        operationIdentity: 'operation-1',
        stageIdentity: 'media-1',
        fencingToken: 1,
        providerCallIdempotencyKey: 'media-call-1',
        requestDigest: $request->digest(),
        validatedOutputIdentity: 'media-output-1',
        validatorPolicyIdentity: 'media-validator-v1',
        validatorPolicyDigest: hash('sha256', 'media-validator-v1'),
        allowance: new ProviderCallAllowanceData(1, 500, 500),
        deadline: CarbonImmutable::parse('2030-01-01T00:00:00+00:00'),
    );
}

function websiteMediaExecution(): ProviderExecutionResultData
{
    $usage = new MeasuredUsageData('media-call-1', 1, 100, 50, 'provider', 'model', 'provider-run-1', 'provider', true);

    return ProviderExecutionResultData::validated('media-call-1', 'media-output-1', '{"assets":["asset-1"]}', $usage);
}

function websiteMediaAsset(string $provenanceType = 'provider_generated', string $provenanceIdentity = 'provider-run-1:asset-1'): WebsiteMediaAssetEvidenceData
{
    $licence = new WebsiteMediaLicencePolicyData('provider-commercial-terms-v1', hash('sha256', 'provider-commercial-terms-v1'), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null, false, ['GB']);
    $payload = ['issued_at' => '2029-01-01T00:00:00+00:00', 'licensing_policy_digest' => hash('sha256', 'website-commercial-v1'), 'licensing_policy_identity' => 'website-commercial-v1', 'model_identity' => 'model', 'moderated_asset_manifest_digest' => hash('sha256', 'moderated-assets'), 'provider_identity' => 'provider', 'release_reference' => str_repeat('a', 40), 'release_version' => 'v1.0.0', 'schema_version' => 2];
    $attestation = new WebsiteMediaProviderAttestationData($payload, 'provider-key-1', hash_hmac('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson($payload), str_repeat('p', 32)), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), 'provider', 'model', 'v1.0.0', str_repeat('a', 40), 'website-commercial-v1', hash('sha256', 'website-commercial-v1'), hash('sha256', 'moderated-assets'));

    return new WebsiteMediaAssetEvidenceData(
        assetIdentity: 'asset-1',
        assetDigest: hash('sha256', 'immutable-image-bytes'),
        sizeBytes: 21,
        mimeType: 'image/jpeg',
        width: 1600,
        height: 900,
        provenanceType: $provenanceType,
        provenanceIdentity: $provenanceIdentity,
        rightsHolderIdentity: 'provider-commercial-output',
        licenceIdentity: 'provider-commercial-terms-v1',
        licenceTermsDigest: hash('sha256', 'provider-commercial-terms-v1'),
        usageScope: 'commercial_website',
        locale: 'en-GB',
        altText: 'Shelves inside an independent bookshop.',
        attribution: null,
        moderationVerdict: WebsiteMediaModerationVerdict::Approved,
        moderationPolicyIdentity: 'media-safety-v1',
        moderationPolicyDigest: hash('sha256', 'media-safety-v1'),
        licencePolicy: $licence,
        jurisdiction: 'GB',
        providerAttestation: $attestation,
    );
}

function websiteMediaAttestationVerifier(bool $valid = true): WebsiteMediaProviderAttestationVerifier
{
    return new readonly class($valid) implements WebsiteMediaProviderAttestationVerifier
    {
        public function __construct(private bool $valid) {}

        public function verify(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, WebsiteMediaAssetCandidateData|WebsiteMediaAssetEvidenceData $asset, DateTimeImmutable $now): bool
        {
            return $this->valid;
        }
    };
}

it('builds deterministic bounded media evidence for a validated website version attachment', function (): void {
    $request = websiteMediaRequest();
    $authorization = websiteMediaAuthorization($request);
    $execution = websiteMediaExecution();
    $attachment = UsableVersionAttachmentData::fromValidatedExecution($execution, 'website-version-1', 'publish-operation-1');

    $first = BuildWebsiteMediaResultAction::run($request, $authorization, $execution, [websiteMediaAsset()], $attachment, CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier());
    $second = BuildWebsiteMediaResultAction::run($request, $authorization, $execution, [websiteMediaAsset()], $attachment, CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier());

    expect($first->validated)->toBeTrue()
        ->and($first->refusal)->toBe(WebsiteMediaContractRefusal::None)
        ->and($first->providerCallIdentity)->toBe('media-call-1')
        ->and($first->retryClassification->value)->toBe('not_applicable')
        ->and($first->assets)->toHaveCount(1)
        ->and($first->assets[0]->assetDigest)->toBe(hash('sha256', 'immutable-image-bytes'))
        ->and($first->attachment?->immutableVersionIdentity)->toBe('website-version-1')
        ->and($second->digest())->toBe($first->digest());
});

it('refuses unavailable authority and invalid attachment evidence without provider or publication work', function (): void {
    $request = websiteMediaRequest();
    $authorization = websiteMediaAuthorization($request);
    $execution = websiteMediaExecution();
    $attachment = UsableVersionAttachmentData::fromValidatedExecution($execution, 'website-version-1', 'publish-operation-1');

    $providerUnavailable = BuildWebsiteMediaResultAction::run($request, $authorization, null, [], null, CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier(), providerAvailable: false);
    $releaseUnavailable = BuildWebsiteMediaResultAction::run($request, $authorization, $execution, [websiteMediaAsset()], $attachment, CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier(), releaseAuthorityAvailable: false);
    $wrongExecution = ProviderExecutionResultData::validated('other-call', 'media-output-1', '{"assets":["asset-1"]}', new MeasuredUsageData('other-call', 1, 100, 50, 'provider', 'model', 'provider-run-2', 'provider', true));
    $attachmentMismatch = BuildWebsiteMediaResultAction::run($request, $authorization, $wrongExecution, [websiteMediaAsset()], UsableVersionAttachmentData::fromValidatedExecution($wrongExecution, 'website-version-1', 'publish-operation-1'), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier());

    expect($providerUnavailable->refusal)->toBe(WebsiteMediaContractRefusal::ProviderUnavailable)
        ->and($providerUnavailable->retryClassification->value)->toBe('retryable')
        ->and($providerUnavailable->assets)->toBe([])
        ->and($releaseUnavailable->refusal)->toBe(WebsiteMediaContractRefusal::ReleaseAuthorityUnavailable)
        ->and($releaseUnavailable->retryClassification->value)->toBe('terminal')
        ->and($attachmentMismatch->refusal)->toBe(WebsiteMediaContractRefusal::IdentityMismatch);
});

it('rejects unsafe or unlicensed asset evidence and unbounded requests', function (): void {
    expect(fn (): WebsiteMediaRequestData => new WebsiteMediaRequestData('request', WebsiteMediaAcquisition::Generate, 'Purpose', null, ['image/svg+xml'], 1, 1000, 'en', 'policy', hash('sha256', 'policy'), 'moderation', hash('sha256', 'moderation'), 'GB'))
        ->toThrow(InvalidArgumentException::class, 'MIME')
        ->and(fn (): WebsiteMediaAssetEvidenceData => new WebsiteMediaAssetEvidenceData('asset', hash('sha256', 'bytes'), 5, 'image/jpeg', 1, 1, 'provider_generated', 'run', '', 'terms', hash('sha256', 'terms'), 'commercial_website', 'en', 'Alt', null, WebsiteMediaModerationVerdict::Approved, 'moderation', hash('sha256', 'moderation')))
        ->toThrow(InvalidArgumentException::class, 'rights_holder_identity')
        ->and(fn (): WebsiteMediaRequestData => new WebsiteMediaRequestData('request', WebsiteMediaAcquisition::Generate, '<?php system("id");', null, ['image/jpeg'], 1, 1000, 'en', 'policy', hash('sha256', 'policy'), 'moderation', hash('sha256', 'moderation'), 'GB'))
        ->toThrow(InvalidArgumentException::class, 'executable');
});

it('rejects unverifiable signed membership and acquisition-specific provenance directly', function (): void {
    $request = websiteMediaRequest();
    $authorization = websiteMediaAuthorization($request);
    $execution = websiteMediaExecution();
    $attachment = UsableVersionAttachmentData::fromValidatedExecution($execution, 'website-version-1', 'publish-operation-1');

    $unverifiable = BuildWebsiteMediaResultAction::run($request, $authorization, $execution, [websiteMediaAsset()], $attachment, CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier(false));
    $wrongProvenance = BuildWebsiteMediaResultAction::run($request, $authorization, $execution, [websiteMediaAsset('approved_source', 'source-1')], $attachment, CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier());
    $selectionRequest = new WebsiteMediaRequestData('media-request-2', WebsiteMediaAcquisition::Select, 'A quiet editorial photograph of an independent bookshop.', 'approved-source-1', ['image/jpeg'], 1, 5_000_000, 'en-GB', 'website-commercial-v1', hash('sha256', 'website-commercial-v1'), 'media-safety-v1', hash('sha256', 'media-safety-v1'), 'GB');
    $selectionAuthorization = websiteMediaAuthorization($selectionRequest);
    $wrongSelectionSource = BuildWebsiteMediaResultAction::run($selectionRequest, $selectionAuthorization, $execution, [websiteMediaAsset('approved_source', 'other-source')], $attachment, CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), websiteMediaAttestationVerifier());

    expect($unverifiable->refusal)->toBe(WebsiteMediaContractRefusal::InvalidAssetEvidence)
        ->and($wrongProvenance->refusal)->toBe(WebsiteMediaContractRefusal::InvalidAssetEvidence)
        ->and($wrongSelectionSource->refusal)->toBe(WebsiteMediaContractRefusal::InvalidAssetEvidence);
});
