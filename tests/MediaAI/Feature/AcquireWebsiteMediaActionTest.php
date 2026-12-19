<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Data\Ai\MeasuredUsageData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAllowanceData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Enums\Ai\ContractRefusal;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\MediaAI\Actions\AcquireWebsiteMediaAction;
use Capell\MediaAI\Contracts\WebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Contracts\WebsiteMediaAssetRepository;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaLicencePolicyData;
use Capell\MediaAI\Data\WebsiteMediaProviderAttestationData;
use Capell\MediaAI\Data\WebsiteMediaProviderResponseData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaSigningKeyData;
use Capell\MediaAI\Enums\WebsiteMediaAcquisition;
use Capell\MediaAI\Enums\WebsiteMediaContractRefusal;
use Capell\MediaAI\Enums\WebsiteMediaModerationVerdict;
use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use Capell\MediaAI\Support\FilesystemWebsiteMediaAssetRepository;
use Capell\MediaAI\Support\KeyringWebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Support\UnavailableWebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Support\UnavailableWebsiteMediaAssetRepository;
use Capell\MediaAI\Tests\Fixtures\RecordingWebsiteMediaAcquisitionProvider;
use Carbon\CarbonImmutable;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Storage;

function acquisitionRequest(): WebsiteMediaRequestData
{
    return new WebsiteMediaRequestData('media-request-1', WebsiteMediaAcquisition::Generate, 'An editorial photograph of a bookshop.', null, ['image/jpeg'], 1, 1000, 'en-GB', 'commercial-v1', hash('sha256', 'commercial-v1'), 'media-safety-v1', hash('sha256', 'media-safety-v1'), 'GB');
}

function acquisitionAuthorization(WebsiteMediaRequestData $request): ProviderCallAuthorizationData
{
    return new ProviderCallAuthorizationData('reservation-1', 'operation-1', 'stage-1', 4, 'provider-call-1', $request->digest(), 'validated-output-1', 'validator-v1', hash('sha256', 'validator-v1'), new ProviderCallAllowanceData(1, 100, 100), CarbonImmutable::parse('2030-01-01T00:00:00+00:00'));
}

function acquisitionCandidate(): WebsiteMediaAssetCandidateData
{
    $licence = new WebsiteMediaLicencePolicyData('commercial-terms-v1', hash('sha256', 'commercial-terms-v1'), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null, false, ['GB']);
    $request = acquisitionRequest();
    $authorization = acquisitionAuthorization($request);
    $assetPayload = ['alt_text' => 'Shelves inside an independent bookshop.', 'attribution' => null, 'bytes_base64' => base64_encode('immutable-jpeg-bytes'), 'height' => 900, 'licence_identity' => 'commercial-terms-v1', 'licence_terms_digest' => hash('sha256', 'commercial-terms-v1'), 'locale' => 'en-GB', 'mime_type' => 'image/jpeg', 'moderation_policy_digest' => hash('sha256', 'media-safety-v1'), 'moderation_policy_identity' => 'media-safety-v1', 'moderation_verdict' => 'approved', 'provenance_identity' => 'provider-run-1:asset-1', 'provenance_type' => 'provider_generated', 'rights_holder_identity' => 'provider-commercial-output', 'usage_scope' => 'commercial_website', 'width' => 1600];
    $moderatedDigest = hash('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson(['assets' => [$assetPayload], 'schema_version' => 1]));
    $payload = ['assets' => [$assetPayload], 'authorization_digest' => $authorization->digest(), 'fencing_token' => 4, 'issued_at' => '2029-01-01T00:00:00+00:00', 'licensing_policy_digest' => hash('sha256', 'commercial-v1'), 'licensing_policy_identity' => 'commercial-v1', 'model_identity' => 'image-model', 'moderated_asset_manifest_digest' => $moderatedDigest, 'operation_identity' => 'operation-1', 'provider_call_identity' => 'provider-call-1', 'provider_identity' => 'provider', 'release_reference' => str_repeat('a', 40), 'release_version' => 'v1.0.0', 'request_digest' => $request->digest(), 'schema_version' => 2, 'stage_identity' => 'stage-1'];
    $attestation = new WebsiteMediaProviderAttestationData($payload, 'provider-key-1', hash_hmac('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson($payload), str_repeat('p', 32)), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'), 'provider', 'image-model', 'v1.0.0', str_repeat('a', 40), 'commercial-v1', hash('sha256', 'commercial-v1'), $moderatedDigest);

    return new WebsiteMediaAssetCandidateData('immutable-jpeg-bytes', 'image/jpeg', 1600, 900, 'provider_generated', 'provider-run-1:asset-1', 'provider-commercial-output', 'commercial-terms-v1', hash('sha256', 'commercial-terms-v1'), 'commercial_website', 'en-GB', 'Shelves inside an independent bookshop.', null, WebsiteMediaModerationVerdict::Approved, 'media-safety-v1', hash('sha256', 'media-safety-v1'), $licence, 'GB', $attestation);
}

function acquisitionKeyringAttestationVerifier(): WebsiteMediaProviderAttestationVerifier
{
    return new KeyringWebsiteMediaProviderAttestationVerifier([new WebsiteMediaSigningKeyData('provider-key-1', str_repeat('p', 32), false, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null)], 'provider', 'image-model', 'v1.0.0', str_repeat('a', 40));
}

/** @return list<WebsiteMediaSigningKeyData> */
function acquisitionSigningKeys(): array
{
    return [new WebsiteMediaSigningKeyData('media-key-2026-01', str_repeat('s', 32), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null)];
}

function acquisitionAttestationVerifier(): WebsiteMediaProviderAttestationVerifier
{
    return new class implements WebsiteMediaProviderAttestationVerifier
    {
        public function verify(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, WebsiteMediaAssetCandidateData|WebsiteMediaAssetEvidenceData $asset, DateTimeImmutable $now): bool
        {
            return $asset->providerAttestation instanceof WebsiteMediaProviderAttestationData;
        }
    };
}

/** @param list<WebsiteMediaAssetCandidateData> $assets */
function acquisitionProviderResponse(array $assets): WebsiteMediaProviderResponseData
{
    $manifest = CanonicalWebsiteMediaContract::canonicalArrayJson(['assets' => array_map(static fn (WebsiteMediaAssetCandidateData $asset): array => $asset->toCanonicalArray(), $assets), 'schema_version' => 2]);
    $execution = ProviderExecutionResultData::validated('provider-call-1', 'validated-output-1', $manifest, new MeasuredUsageData('provider-call-1', 1, 20, 10, 'provider', 'image-model', 'provider-run-1', 'provider', true));

    return new WebsiteMediaProviderResponseData($execution, $assets);
}

it('executes an authorized acquisition and persists immutable signed asset evidence', function (): void {
    Storage::fake('website-media');
    $request = acquisitionRequest();
    $authorization = acquisitionAuthorization($request);
    $response = acquisitionProviderResponse([acquisitionCandidate()]);
    $provider = new RecordingWebsiteMediaAcquisitionProvider(true, $response);
    $repository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-2026-01', acquisitionSigningKeys());
    $first = new AcquireWebsiteMediaAction($provider, $repository, acquisitionAttestationVerifier())->handle($request, $authorization, 'website-version-1', 'publication-1', CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));
    $second = new AcquireWebsiteMediaAction($provider, $repository, acquisitionAttestationVerifier())->handle($request, $authorization, 'website-version-1', 'publication-1', CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($first->result->validated)->toBeTrue()
        ->and($first->receipts)->toHaveCount(1)
        ->and($first->receipts[0]->signatureIsValid(str_repeat('s', 32)))->toBeTrue()
        ->and($first->receipts[0]->requestDigest)->toBe($request->digest())
        ->and($first->receipts[0]->fencingToken)->toBe(4)
        ->and($first->receipts[0]->providerExecutionDigest)->toBe($response->execution->digest())
        ->and($first->receipts[0]->asset->moderationVerdict)->toBe(WebsiteMediaModerationVerdict::Approved)
        ->and($first->receipts[0]->asset->moderationPolicyDigest)->toBe($request->moderationPolicyDigest)
        ->and(Storage::disk('website-media')->get($first->receipts[0]->storageReference))->toBe('immutable-jpeg-bytes')
        ->and($second->digest())->toBe($first->digest())
        ->and($provider->calls)->toBe(2);

    Storage::disk('website-media')->put($first->receipts[0]->storageReference, 'tampered');
    expect($repository->verify($first->receipts[0], CarbonImmutable::parse('2029-01-01T00:00:00+00:00')))->toBeFalse();
});

it('verifies receipts signed by a non-revoked historical key after signer rotation', function (): void {
    Storage::fake('website-media');
    $request = acquisitionRequest();
    $authorization = acquisitionAuthorization($request);
    $provider = new RecordingWebsiteMediaAcquisitionProvider(true, acquisitionProviderResponse([acquisitionCandidate()]));
    $oldKey = new WebsiteMediaSigningKeyData('media-key-old', str_repeat('o', 32), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), CarbonImmutable::parse('2029-01-02T00:00:00+00:00'));
    $oldRepository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-old', [$oldKey]);
    $receipt = new AcquireWebsiteMediaAction($provider, $oldRepository, acquisitionAttestationVerifier())->handle($request, $authorization, 'website-version-1', 'publication-1', CarbonImmutable::parse('2029-01-01T00:00:00+00:00'))->receipts[0];
    $rotatedRepository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-new', [
        new WebsiteMediaSigningKeyData('media-key-new', str_repeat('n', 32), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null),
        new WebsiteMediaSigningKeyData('media-key-old', str_repeat('o', 32), false, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), CarbonImmutable::parse('2029-01-02T00:00:00+00:00')),
    ]);
    $revokedRepository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-new', [
        new WebsiteMediaSigningKeyData('media-key-new', str_repeat('n', 32), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null),
        new WebsiteMediaSigningKeyData('media-key-old', str_repeat('o', 32), false, true, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), CarbonImmutable::parse('2029-01-02T00:00:00+00:00')),
    ]);

    expect($rotatedRepository->verify($receipt, CarbonImmutable::parse('2029-02-01T00:00:00+00:00')))->toBeTrue()
        ->and($revokedRepository->verify($receipt, CarbonImmutable::parse('2029-02-01T00:00:00+00:00')))->toBeFalse();
});

it('reloads and verifies a persisted v2 receipt and referenced provider envelope after restart', function (): void {
    Storage::fake('website-media');
    $request = acquisitionRequest();
    $authorization = acquisitionAuthorization($request);
    $provider = new RecordingWebsiteMediaAcquisitionProvider(true, acquisitionProviderResponse([acquisitionCandidate()]));
    $repository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-2026-01', acquisitionSigningKeys());
    $result = new AcquireWebsiteMediaAction($provider, $repository, acquisitionKeyringAttestationVerifier())->handle($request, $authorization, 'website-version-1', 'publication-1', CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));
    $receiptReference = collect(Storage::disk('website-media')->allFiles('approved/receipts'))->sole();
    $restartedRepository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-2026-01', acquisitionSigningKeys());

    $loaded = $restartedRepository->load($receiptReference, $request, $authorization, acquisitionKeyringAttestationVerifier(), CarbonImmutable::parse('2029-01-02T00:00:00+00:00'));

    expect($loaded?->canonicalJson())->toBe($result->receipts[0]->canonicalJson());

    $attestationReference = $loaded?->asset->providerAttestationReference;
    expect($attestationReference)->toBeString();
    Storage::disk('website-media')->put((string) $attestationReference, '{"tampered":true}');

    expect($restartedRepository->load($receiptReference, $request, $authorization, acquisitionKeyringAttestationVerifier(), CarbonImmutable::parse('2029-01-02T00:00:00+00:00')))->toBeNull();
});

it('refuses before provider spend when immutable release authority is unavailable', function (): void {
    $request = acquisitionRequest();
    $response = acquisitionProviderResponse([acquisitionCandidate()]);
    $provider = new RecordingWebsiteMediaAcquisitionProvider(true, $response);

    $result = new AcquireWebsiteMediaAction($provider, new UnavailableWebsiteMediaAssetRepository, acquisitionAttestationVerifier())->handle($request, acquisitionAuthorization($request), 'website-version-1', 'publication-1', CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($result->result->validated)->toBeFalse()
        ->and($result->result->refusal)->toBe(WebsiteMediaContractRefusal::ReleaseAuthorityUnavailable)
        ->and($result->result->retryClassification)->toBe(RetryClassification::Terminal)
        ->and($result->receipts)->toBe([])
        ->and($provider->calls)->toBe(0);
});

it('preserves explicit provider refusal and retry classification without persisting assets', function (): void {
    Storage::fake('website-media');
    $request = acquisitionRequest();
    $execution = ProviderExecutionResultData::refused('provider-call-1', ContractRefusal::ProviderError, 'provider_busy', RetryClassification::Retryable);
    $provider = new RecordingWebsiteMediaAcquisitionProvider(true, new WebsiteMediaProviderResponseData($execution, []));
    $repository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-2026-01', acquisitionSigningKeys());

    $result = new AcquireWebsiteMediaAction($provider, $repository, acquisitionAttestationVerifier())->handle($request, acquisitionAuthorization($request), 'website-version-1', 'publication-1', CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($result->result->validated)->toBeFalse()
        ->and($result->result->refusal)->toBe(WebsiteMediaContractRefusal::InvalidExecution)
        ->and($result->result->retryClassification)->toBe(RetryClassification::Retryable)
        ->and(Storage::disk('website-media')->allFiles())->toBe([]);
});

it('refuses mismatched publication authority before persisting provider assets', function (): void {
    Storage::fake('website-media');
    $request = acquisitionRequest();
    $response = acquisitionProviderResponse([acquisitionCandidate()]);
    $provider = new RecordingWebsiteMediaAcquisitionProvider(true, $response);
    $repository = new FilesystemWebsiteMediaAssetRepository(resolve(FilesystemManager::class), 'website-media', 'approved', 'media-key-2026-01', acquisitionSigningKeys());
    $authorization = acquisitionAuthorization($request);
    $authorization = new ProviderCallAuthorizationData($authorization->reservationReference, $authorization->operationIdentity, $authorization->stageIdentity, $authorization->fencingToken, $authorization->providerCallIdempotencyKey, $authorization->requestDigest, 'other-output', $authorization->validatorPolicyIdentity, $authorization->validatorPolicyDigest, $authorization->allowance, $authorization->deadline);

    $result = new AcquireWebsiteMediaAction($provider, $repository, acquisitionAttestationVerifier())->handle($request, $authorization, 'website-version-1', 'publication-1', CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($result->result->refusal)->toBe(WebsiteMediaContractRefusal::IdentityMismatch)
        ->and(Storage::disk('website-media')->allFiles())->toBe([]);
});

it('rejects provider output that does not bind the exact asset manifest', function (): void {
    $execution = ProviderExecutionResultData::validated('provider-call-1', 'validated-output-1', '{"assets":[]}', new MeasuredUsageData('provider-call-1', 1, 20, 10, 'provider', 'image-model', 'provider-run-1', 'provider', true));

    expect(fn (): WebsiteMediaProviderResponseData => new WebsiteMediaProviderResponseData($execution, [acquisitionCandidate()]))
        ->toThrow(InvalidArgumentException::class, 'exact ordered asset manifest');
});

it('publishes fail-closed app-consumable provider and repository contracts by default', function (): void {
    expect(resolve(WebsiteMediaAcquisitionProvider::class))->toBeInstanceOf(UnavailableWebsiteMediaAcquisitionProvider::class)
        ->and(resolve(WebsiteMediaAssetRepository::class))->toBeInstanceOf(UnavailableWebsiteMediaAssetRepository::class);
});
