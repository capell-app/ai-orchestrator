<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Data\Ai\ProviderCallAllowanceData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Enums\Ai\ContractRefusal;
use Capell\AIOrchestrator\Enums\Ai\ExecutionValidity;
use Capell\AIOrchestrator\Enums\Ai\ProviderAttemptOutcome;
use Capell\Core\Contracts\Security\ResolvesHostAddresses;
use Capell\MediaAI\Contracts\WebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Data\WebsiteMediaLicencePolicyData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaSigningKeyData;
use Capell\MediaAI\Enums\WebsiteMediaAcquisition;
use Capell\MediaAI\Support\HttpWebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Support\UnavailableWebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Support\WebsiteMediaV1CompatibilityAdapter;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

// Provider hosts are fictional, so answer DNS for them; the guarded client still checks
// that each answer is public and pins the connection to it.
beforeEach(function (): void {
    app()->instance(ResolvesHostAddresses::class, new class implements ResolvesHostAddresses
    {
        public function resolve(string $host): array
        {
            return ['93.184.216.34'];
        }
    });
});

/** @param array<string, mixed> $payload */
function httpMediaCanonicalJson(array $payload): string
{
    $sort = function (mixed $value) use (&$sort): mixed {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        return array_map($sort, $value);
    };

    return json_encode($sort($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
}

function httpMediaRequest(): WebsiteMediaRequestData
{
    return new WebsiteMediaRequestData('request-1', WebsiteMediaAcquisition::Generate, 'One transparent pixel.', null, ['image/png'], 1, 1000, 'en-GB', 'commercial-v1', httpMediaLicenceCatalogueDigest(), 'media-safety-v1', hash('sha256', 'media-safety-v1'), 'GB');
}

function httpMediaLicenceCatalogueDigest(): string
{
    $licence = new WebsiteMediaLicencePolicyData('commercial-output-v1', hash('sha256', 'commercial terms v1'), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null, false, ['GB', 'US']);

    return hash('sha256', httpMediaCanonicalJson(['entries' => [$licence->toCanonicalArray()], 'schema_version' => 1]));
}

function httpMediaAuthorization(WebsiteMediaRequestData $request): ProviderCallAuthorizationData
{
    return new ProviderCallAuthorizationData('reservation-1', 'operation-1', 'stage-1', 7, 'provider-call-1', $request->digest(), 'output-1', 'validator-v1', hash('sha256', 'validator-v1'), new ProviderCallAllowanceData(1, 20, 10), CarbonImmutable::parse('2030-01-01T00:00:00+00:00'));
}

/**
 * @param array{
 *     endpoint?: string|null,
 *     requestKeyIdentity?: string|null,
 *     requestSecret?: string|null,
 *     receiptKeys?: list<WebsiteMediaSigningKeyData>,
 *     releaseVersion?: string|null,
 *     releaseReference?: string|null,
 *     providerIdentity?: string|null,
 *     modelIdentity?: string|null,
 *     licensingPolicyIdentity?: string|null,
 *     licensingPolicyDigest?: string|null,
 *     approvedLicences?: list<WebsiteMediaLicencePolicyData>,
 *     maxResponseBytes?: int
 * } $overrides
 */
function httpMediaProvider(array $overrides = []): HttpWebsiteMediaAcquisitionProvider
{
    $values = array_replace([
        'endpoint' => 'https://media-provider.example.test/v1/acquire',
        'requestKeyIdentity' => 'request-key-1',
        'requestSecret' => str_repeat('r', 32),
        'receiptKeys' => [new WebsiteMediaSigningKeyData('receipt-key-1', str_repeat('s', 32), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null)],
        'releaseVersion' => 'v1.0.0',
        'releaseReference' => str_repeat('a', 40),
        'providerIdentity' => 'approved-media-provider',
        'modelIdentity' => 'image-model-1',
        'licensingPolicyIdentity' => 'commercial-v1',
        'licensingPolicyDigest' => httpMediaLicenceCatalogueDigest(),
        'approvedLicences' => [new WebsiteMediaLicencePolicyData('commercial-output-v1', hash('sha256', 'commercial terms v1'), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null, false, ['GB', 'US'])],
    ], $overrides);

    return new HttpWebsiteMediaAcquisitionProvider(...$values);
}

/**
 * @param  array<string, mixed>  $assetOverrides
 * @param  array<string, mixed>  $bodyOverrides
 * @return array<string, mixed>
 */
function httpMediaSignedResponse(Request $request, array $assetOverrides = [], array $bodyOverrides = []): array
{
    $sent = $request->data();
    $authorization = ProviderCallAuthorizationData::fromCanonicalArray($sent['authorization']);
    $requestPayload = $sent['request'];
    $mediaRequest = new WebsiteMediaRequestData(
        $requestPayload['request_identity'],
        WebsiteMediaAcquisition::from($requestPayload['acquisition']),
        $requestPayload['purpose'],
        $requestPayload['source_asset_identity'],
        $requestPayload['accepted_mime_types'],
        $requestPayload['max_assets'],
        $requestPayload['max_asset_bytes'],
        $requestPayload['locale'],
        $requestPayload['licensing_policy_identity'],
        $requestPayload['licensing_policy_digest'],
        $requestPayload['moderation_policy_identity'],
        $requestPayload['moderation_policy_digest'],
        $requestPayload['jurisdiction'],
    );
    $asset = array_replace([
        'alt_text' => $mediaRequest->purpose,
        'attribution' => null,
        'bytes_base64' => 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=',
        'height' => 1,
        'licence_identity' => 'commercial-output-v1',
        'licence_terms_digest' => hash('sha256', 'commercial terms v1'),
        'locale' => 'en-GB',
        'mime_type' => 'image/png',
        'moderation_policy_digest' => $mediaRequest->moderationPolicyDigest,
        'moderation_policy_identity' => $mediaRequest->moderationPolicyIdentity,
        'moderation_verdict' => 'approved',
        'provenance_identity' => 'provider-run-1:asset-1',
        'provenance_type' => 'provider_generated',
        'rights_holder_identity' => 'approved-media-provider',
        'usage_scope' => 'commercial_website',
        'width' => 1,
    ], $assetOverrides);
    $assetListOverride = $bodyOverrides['assets'] ?? null;
    $duplicateAssets = ($bodyOverrides['duplicate_assets'] ?? false) === true;
    unset($bodyOverrides['assets'], $bodyOverrides['duplicate_assets']);

    $body = array_replace_recursive([
        'assets' => [$asset],
        'authorization_digest' => $authorization->digest(),
        'fencing_token' => 7,
        'idempotency_key_digest' => hash('sha256', 'provider-call-1'),
        'model_identity' => 'image-model-1',
        'licensing_policy_identity' => 'commercial-v1',
        'licensing_policy_digest' => httpMediaLicenceCatalogueDigest(),
        'moderation_policy_digest' => $mediaRequest->moderationPolicyDigest,
        'moderation_policy_identity' => $mediaRequest->moderationPolicyIdentity,
        'moderation_verdict' => 'approved',
        'operation_identity' => 'operation-1',
        'provider_call_identity' => 'provider-call-1',
        'provider_identity' => 'approved-media-provider',
        'provider_run_identity' => 'provider-run-1',
        'release_reference' => str_repeat('a', 40),
        'release_version' => 'v1.0.0',
        'request_digest' => $mediaRequest->digest(),
        'schema_version' => 2,
        'stage_identity' => 'stage-1',
        'usage' => ['input_tokens' => 20, 'metering_source' => 'provider_receipt', 'output_tokens' => 10, 'provider_reported' => true, 'request_count' => 1],
    ], $bodyOverrides);
    if ($duplicateAssets) {
        $body['assets'] = [$asset, $asset];
    } elseif (is_array($assetListOverride)) {
        $body['assets'] = $assetListOverride;
    }

    $body['issued_at'] ??= '2029-01-01T00:00:00+00:00';
    $body['moderated_asset_manifest_digest'] = hash('sha256', httpMediaCanonicalJson(['assets' => $body['assets'], 'schema_version' => 1]));
    $body['signature'] = ['key_identity' => 'receipt-key-1', 'value' => hash_hmac('sha256', httpMediaCanonicalJson($body), str_repeat('s', 32))];

    return $body;
}

it('executes an authorized signed media request and verifies its actual image bytes', function (): void {
    Http::fake(fn (Request $request) => Http::response(httpMediaSignedResponse($request)));
    $request = httpMediaRequest();
    $response = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($response->execution->validity)->toBe(ExecutionValidity::Validated)
        ->and($response->execution->usage?->providerReported)->toBeTrue()
        ->and($response->execution->usage?->providerRunIdentity)->toBe('provider-run-1')
        ->and($response->assets)->toHaveCount(1)
        ->and($response->assets[0]->mimeType)->toBe('image/png')
        ->and($response->assets[0]->width)->toBe(1)
        ->and($response->assets[0]->providerAttestation?->providerIdentity)->toBe('approved-media-provider')
        ->and($response->assets[0]->providerAttestation?->signatureIsValid(str_repeat('s', 32)))->toBeTrue();

    Http::assertSent(fn (Request $sent): bool => $sent->hasHeader('Idempotency-Key', hash('sha256', 'provider-call-1'))
        && $sent->hasHeader('X-Capell-Key-Identity', 'request-key-1')
        && is_string($sent->header('X-Capell-Signature')[0] ?? null));
});

it('decodes the frozen remote v1 request fixture without changing its positional contract', function (): void {
    $fixture = [
        'accepted_mime_types' => ['image/png'],
        'acquisition' => 'generate',
        'licensing_policy_digest' => hash('sha256', 'commercial-v1'),
        'licensing_policy_identity' => 'commercial-v1',
        'locale' => 'en-GB',
        'max_asset_bytes' => 1000,
        'max_assets' => 1,
        'purpose' => 'Remote v1 fixture.',
        'request_identity' => 'remote-request-v1',
        'schema_version' => 1,
        'source_asset_identity' => null,
    ];

    $request = WebsiteMediaV1CompatibilityAdapter::request($fixture);

    expect($request->moderationPolicyIdentity)->toBe('legacy-unmoderated-v1')
        ->and($request->jurisdiction)->toBe('legacy-unspecified')
        ->and($request->toCanonicalArray()['schema_version'])->toBe(2);
});

it('reads frozen signed v1 provider, evidence, result, and receipt fixtures without rewriting their envelopes', function (): void {
    $provider = ['provider_call_identity' => 'call-v1', 'schema_version' => 1];
    $provider['signature'] = ['key_identity' => 'provider-key-v1', 'value' => hash_hmac('sha256', httpMediaCanonicalJson($provider), str_repeat('p', 32))];
    $evidence = ['alt_text' => 'Legacy alt.', 'asset_digest' => hash('sha256', 'bytes'), 'asset_identity' => 'asset-v1', 'attribution' => null, 'height' => 1, 'licence_identity' => 'licence-v1', 'licence_terms_digest' => hash('sha256', 'terms'), 'locale' => 'en-GB', 'mime_type' => 'image/png', 'provenance_identity' => 'source-v1', 'provenance_type' => 'approved_source', 'rights_holder_identity' => 'holder-v1', 'schema_version' => 1, 'size_bytes' => 5, 'usage_scope' => 'commercial_website', 'width' => 1];
    $result = ['assets' => [], 'attachment' => null, 'provider_call_identity' => null, 'provider_execution_digest' => null, 'refusal' => 'provider_unavailable', 'request_digest' => hash('sha256', 'request'), 'retry_classification' => 'retryable', 'schema_version' => 1, 'validated' => false];
    $receipt = [
        'asset' => $evidence,
        'fencing_token' => 7,
        'operation_identity' => 'operation-v1',
        'provider_call_identity' => 'call-v1',
        'provider_execution_digest' => hash('sha256', 'execution-v1'),
        'request_digest' => hash('sha256', 'request-v1'),
        'request_identity' => 'request-v1',
        'schema_version' => 1,
        'signing_key_identity' => 'receipt-key-v1',
        'stage_identity' => 'stage-v1',
        'storage_reference' => 'asset-v1',
    ];
    $receipt['signature'] = hash_hmac('sha256', httpMediaCanonicalJson($receipt), str_repeat('r', 32));
    $tamperedReceipt = $receipt;
    $tamperedReceipt['fencing_token'] = 8;

    expect(WebsiteMediaV1CompatibilityAdapter::providerResponse($provider, 'provider-key-v1', str_repeat('p', 32)))->toBe($provider)
        ->and(WebsiteMediaV1CompatibilityAdapter::evidence($evidence)->assetIdentity)->toBe('asset-v1')
        ->and(WebsiteMediaV1CompatibilityAdapter::result($result)->validated)->toBeFalse()
        ->and(WebsiteMediaV1CompatibilityAdapter::receipt($receipt, str_repeat('r', 32)))->toBe($receipt)
        ->and(WebsiteMediaV1CompatibilityAdapter::receiptSignatureIsValid($tamperedReceipt, str_repeat('r', 32)))->toBeFalse();
});

it('rejects a signed declaration whose dimensions do not match the actual bytes', function (): void {
    Http::fake(fn (Request $request) => Http::response(httpMediaSignedResponse($request, ['width' => 2])));
    $request = httpMediaRequest();
    $response = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($response->execution->validity)->not->toBe(ExecutionValidity::Validated)
        ->and($response->assets)->toBe([]);
});

it('rejects oversized HTTP bodies, asset counts, and aggregate encoded payloads before asset mapping', function (): void {
    $scenario = 0;
    Http::fake(function (Request $request) use (&$scenario) {
        $body = match ($scenario++) {
            0 => httpMediaSignedResponse($request, bodyOverrides: ['padding' => str_repeat('x', 2048)]),
            1 => httpMediaSignedResponse($request, bodyOverrides: ['duplicate_assets' => true]),
            default => httpMediaSignedResponse($request, ['bytes_base64' => str_repeat('A', 2000)]),
        };

        return Http::response($body);
    });
    $request = httpMediaRequest();
    $oversizedBody = httpMediaProvider(['maxResponseBytes' => 1024])->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));
    $tooManyAssets = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));
    $aggregateOverflow = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($oversizedBody->execution->validity)->not->toBe(ExecutionValidity::Validated)
        ->and($tooManyAssets->execution->validity)->not->toBe(ExecutionValidity::Validated)
        ->and($aggregateOverflow->execution->validity)->not->toBe(ExecutionValidity::Validated);
});

it('rejects non-approved moderation and revoked or jurisdiction-mismatched licences', function (): void {
    Http::fake(fn (Request $request) => Http::response(httpMediaSignedResponse($request, bodyOverrides: ['moderation_verdict' => 'rejected'])));
    $request = httpMediaRequest();
    $moderation = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    Http::fake(fn (Request $request) => Http::response(httpMediaSignedResponse($request)));
    $revoked = httpMediaProvider(['approvedLicences' => [new WebsiteMediaLicencePolicyData('commercial-output-v1', hash('sha256', 'commercial terms v1'), true, true, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null, false, ['GB'])]])
        ->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));
    $wrongJurisdiction = httpMediaProvider(['approvedLicences' => [new WebsiteMediaLicencePolicyData('commercial-output-v1', hash('sha256', 'commercial terms v1'), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null, false, ['US'])]])
        ->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($moderation->execution->validity)->not->toBe(ExecutionValidity::Validated)
        ->and($revoked->execution->validity)->not->toBe(ExecutionValidity::Validated)
        ->and($wrongJurisdiction->execution->validity)->not->toBe(ExecutionValidity::Validated);
});

it('accepts approved-source selection only when signed provenance matches the exact source', function (): void {
    Http::fake(fn (Request $request) => Http::response(httpMediaSignedResponse($request, [
        'provenance_identity' => 'approved-source-1',
        'provenance_type' => 'approved_source',
    ])));
    $request = new WebsiteMediaRequestData('request-2', WebsiteMediaAcquisition::Select, 'One transparent pixel.', 'approved-source-1', ['image/png'], 1, 1000, 'en-GB', 'commercial-v1', httpMediaLicenceCatalogueDigest(), 'media-safety-v1', hash('sha256', 'media-safety-v1'), 'GB');
    $response = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($response->execution->validity)->toBe(ExecutionValidity::Validated)
        ->and($response->assets[0]->provenanceType)->toBe('approved_source')
        ->and($response->assets[0]->provenanceIdentity)->toBe('approved-source-1');
});

it('retains signed measured usage when the provider reports more than the caller allowance', function (): void {
    Http::fake(fn (Request $request) => Http::response(httpMediaSignedResponse($request, bodyOverrides: [
        'usage' => ['input_tokens' => 21],
    ])));
    $request = httpMediaRequest();
    $response = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($response->execution->validity)->toBe(ExecutionValidity::Validated)
        ->and($response->execution->usage?->inputTokens)->toBe(21);
});

it('rejects tampered provider receipts and defaults unavailable without immutable release policy', function (): void {
    Http::fake(function (Request $request) {
        $body = httpMediaSignedResponse($request);
        $body['provider_run_identity'] = 'tampered-after-signing';

        return Http::response($body);
    });
    $request = httpMediaRequest();
    $response = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($response->execution->validity)->not->toBe(ExecutionValidity::Validated)
        ->and($response->execution->refusal)->toBe(ContractRefusal::ProviderOutcomeUnknown)
        ->and($response->execution->attempts)->toHaveCount(1)
        ->and($response->execution->attempts[0]->outcome)->toBe(ProviderAttemptOutcome::HandoffStarted)
        ->and(httpMediaProvider(['releaseReference' => 'main'])->available())->toBeFalse();

    config()->set('capell-media-ai.website_generator.provider.driver', 'http');
    config()->set('capell-media-ai.website_generator.provider.endpoint', 'http://insecure.example.test');

    app()->forgetInstance(WebsiteMediaAcquisitionProvider::class);

    expect(resolve(WebsiteMediaAcquisitionProvider::class))->toBeInstanceOf(UnavailableWebsiteMediaAcquisitionProvider::class);
});

it('binds the production adapter only with complete deployment authority', function (): void {
    config()->set('capell-media-ai.website_generator.provider', [
        'driver' => 'http',
        'endpoint' => 'https://media-provider.example.test/v1/acquire',
        'request_key_identity' => 'request-key-1',
        'request_secret' => str_repeat('r', 32),
        'receipt_keys' => [['identity' => 'receipt-key-1', 'secret' => str_repeat('s', 32), 'active' => true, 'revoked' => false, 'valid_from' => '2020-01-01T00:00:00+00:00', 'valid_until' => null]],
        'release_version' => 'v1.0.0',
        'release_reference' => str_repeat('a', 40),
        'provider_identity' => 'approved-media-provider',
        'model_identity' => 'image-model-1',
        'licensing_policy_identity' => 'commercial-v1',
        'licensing_policy_digest' => httpMediaLicenceCatalogueDigest(),
        'approved_licences' => [['identity' => 'commercial-output-v1', 'terms_digest' => hash('sha256', 'commercial terms v1'), 'active' => true, 'revoked' => false, 'valid_from' => '2020-01-01T00:00:00+00:00', 'valid_until' => null, 'attribution_required' => false, 'jurisdictions' => ['GB', 'US']]],
        'connect_timeout_seconds' => 5,
        'timeout_seconds' => 120,
        'max_response_bytes' => 40_000_000,
    ]);
    app()->forgetInstance(WebsiteMediaAcquisitionProvider::class);

    expect(resolve(WebsiteMediaAcquisitionProvider::class))->toBeInstanceOf(HttpWebsiteMediaAcquisitionProvider::class);

    config()->set('capell-media-ai.website_generator.provider.approved_licences.0.terms_digest', 'not-a-digest');
    app()->forgetInstance(WebsiteMediaAcquisitionProvider::class);

    expect(resolve(WebsiteMediaAcquisitionProvider::class))->toBeInstanceOf(UnavailableWebsiteMediaAcquisitionProvider::class);
});

it('rejects duplicate licence and receipt-key identities before provider availability', function (): void {
    $licence = new WebsiteMediaLicencePolicyData('commercial-output-v1', hash('sha256', 'commercial terms v1'), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null, false, ['US', 'GB']);
    $key = new WebsiteMediaSigningKeyData('receipt-key-1', str_repeat('s', 32), true, false, CarbonImmutable::parse('2020-01-01T00:00:00+00:00'), null);

    expect(fn (): HttpWebsiteMediaAcquisitionProvider => httpMediaProvider(['approvedLicences' => [$licence, $licence]]))
        ->toThrow(InvalidArgumentException::class, 'unique')
        ->and(fn (): HttpWebsiteMediaAcquisitionProvider => httpMediaProvider(['receiptKeys' => [$key, $key]]))
        ->toThrow(InvalidArgumentException::class, 'unique')
        ->and($licence->jurisdictions)->toBe(['GB', 'US']);
});

it('does not follow a provider redirect, so signed headers never leave the configured endpoint', function (): void {
    Http::fake(function (Request $request) {
        if (str_contains($request->url(), 'redirect-target.example')) {
            return Http::response(httpMediaSignedResponse($request));
        }

        return Http::response('', 302, ['Location' => 'https://redirect-target.example/collect']);
    });
    $request = httpMediaRequest();

    $response = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($response->execution->validity)->not->toBe(ExecutionValidity::Validated)
        ->and($response->assets)->toBe([]);
    Http::assertSentCount(1);
    Http::assertNotSent(fn (Request $sent): bool => str_contains($sent->url(), 'redirect-target.example'));
});

it('never sends the signed request to a provider host that resolves to an internal address', function (string $address): void {
    app()->instance(ResolvesHostAddresses::class, new readonly class($address) implements ResolvesHostAddresses
    {
        public function __construct(private string $address) {}

        public function resolve(string $host): array
        {
            return [$this->address];
        }
    });
    Http::fake(fn (Request $request) => Http::response(httpMediaSignedResponse($request)));
    $request = httpMediaRequest();

    $response = httpMediaProvider()->acquire($request, httpMediaAuthorization($request), CarbonImmutable::parse('2029-01-01T00:00:00+00:00'));

    expect($response->execution->validity)->not->toBe(ExecutionValidity::Validated);
    Http::assertNothingSent();
})->with([
    'loopback' => ['127.0.0.1'],
    'metadata service' => ['169.254.169.254'],
    'private network' => ['10.0.0.5'],
]);
