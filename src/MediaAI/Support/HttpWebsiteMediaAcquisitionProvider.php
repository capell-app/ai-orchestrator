<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\AIOrchestrator\Data\Ai\MeasuredUsageData;
use Capell\AIOrchestrator\Data\Ai\ProviderAttemptEvidenceData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Enums\Ai\ContractRefusal;
use Capell\AIOrchestrator\Enums\Ai\ProviderAttemptOutcome;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\Core\Support\Http\OutboundHttp;
use Capell\Core\Support\Http\OutboundHttpPolicy;
use Capell\MediaAI\Contracts\WebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaLicencePolicyData;
use Capell\MediaAI\Data\WebsiteMediaProviderAttestationData;
use Capell\MediaAI\Data\WebsiteMediaProviderResponseData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaSigningKeyData;
use Capell\MediaAI\Enums\WebsiteMediaModerationVerdict;
use DateTimeImmutable;
use InvalidArgumentException;
use Throwable;

final readonly class HttpWebsiteMediaAcquisitionProvider implements WebsiteMediaAcquisitionProvider
{
    /** @var list<WebsiteMediaSigningKeyData> */
    private array $receiptKeys;

    /** @var list<WebsiteMediaLicencePolicyData> */
    private array $approvedLicences;

    /**
     * @param  list<WebsiteMediaSigningKeyData>  $receiptKeys
     * @param  list<WebsiteMediaLicencePolicyData>  $approvedLicences
     */
    public function __construct(
        private ?string $endpoint,
        private ?string $requestKeyIdentity,
        private ?string $requestSecret,
        array $receiptKeys,
        private ?string $releaseVersion,
        private ?string $releaseReference,
        private ?string $providerIdentity,
        private ?string $modelIdentity,
        private ?string $licensingPolicyIdentity,
        private ?string $licensingPolicyDigest,
        array $approvedLicences,
        private int $timeoutSeconds = 120,
        private int $connectTimeoutSeconds = 5,
        private int $maxResponseBytes = 40_000_000,
    ) {
        $this->receiptKeys = $this->uniqueSigningKeys($receiptKeys);
        $this->approvedLicences = $this->uniqueSortedLicences($approvedLicences);
    }

    public function available(): bool
    {
        return is_string($this->endpoint) && str_starts_with($this->endpoint, 'https://')
            && $this->validIdentity($this->requestKeyIdentity)
            && is_string($this->requestSecret) && strlen($this->requestSecret) >= 32
            && $this->receiptKeys !== []
            && is_string($this->releaseVersion) && preg_match('/\Av?\d+\.\d+\.\d+(?:-[0-9A-Za-z.-]+)?\z/', $this->releaseVersion) === 1
            && is_string($this->releaseReference) && preg_match('/\A[a-f0-9]{40}\z/', $this->releaseReference) === 1
            && $this->validIdentity($this->providerIdentity)
            && $this->validIdentity($this->modelIdentity)
            && $this->validIdentity($this->licensingPolicyIdentity)
            && is_string($this->licensingPolicyDigest) && preg_match('/\A[a-f0-9]{64}\z/', $this->licensingPolicyDigest) === 1
            && $this->validLicencePolicy()
            && $this->maxResponseBytes >= 1024
            && hash_equals($this->licensingPolicyDigest, $this->licenceCatalogueDigest());
    }

    public function acquire(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, DateTimeImmutable $now): WebsiteMediaProviderResponseData
    {
        if (! $this->available() || ! hash_equals($request->digest(), $authorization->requestDigest)
            || ! hash_equals((string) $this->licensingPolicyIdentity, $request->licensingPolicyIdentity)
            || ! hash_equals((string) $this->licensingPolicyDigest, $request->licensingPolicyDigest)) {
            return $this->refused($authorization, ContractRefusal::IdentityMismatch, RetryClassification::Terminal);
        }

        try {
            $authorization->assertUsable($authorization->operationIdentity, $authorization->stageIdentity, $authorization->fencingToken, $now);
        } catch (Throwable) {
            return $this->refused($authorization, ContractRefusal::StaleFence, RetryClassification::Terminal);
        }

        $payload = [
            'authorization' => $authorization->toCanonicalArray(),
            'release' => ['reference' => $this->releaseReference, 'version' => $this->releaseVersion],
            'request' => $request->toCanonicalArray(),
            'schema_version' => 2,
        ];
        $attempt = new ProviderAttemptEvidenceData($authorization->providerCallIdempotencyKey, 1, ProviderAttemptOutcome::HandoffStarted, RetryClassification::NotApplicable, null, null);

        try {
            // The guarded client pins a public address, refuses redirects (so the signature and
            // idempotency headers never reach another host) and aborts oversized responses.
            $response = OutboundHttp::guarded(new OutboundHttpPolicy(
                schemes: ['https'],
                ports: [$this->endpointPort()],
                maxBytes: max(1, $this->maxResponseBytes),
                connectTimeoutSeconds: max(1, $this->connectTimeoutSeconds),
                timeoutSeconds: max(1, $this->timeoutSeconds),
            ))
                ->acceptJson()
                ->withHeaders([
                    'Idempotency-Key' => $authorization->providerHeaderIdentity()->value,
                    'X-Capell-Key-Identity' => $this->requestKeyIdentity,
                    'X-Capell-Signature' => hash_hmac('sha256', $this->canonicalJson($payload), (string) $this->requestSecret),
                ])
                ->post((string) $this->endpoint, $payload);
            if (! $response->successful()) {
                return $this->failedAfterHandoff($authorization, $attempt, 'http_' . $response->status());
            }

            $contentLength = $response->header('Content-Length');
            $contentType = $response->header('Content-Type');
            if (! is_string($contentType) || ! str_contains(strtolower($contentType), 'application/json')
                || strlen($response->body()) > $this->maxResponseBytes
                || (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > $this->maxResponseBytes)) {
                return $this->invalidAfterHandoff($authorization, $attempt, ContractRefusal::InvalidOutput);
            }

            $body = $this->object($response->json());
            if ($body === null) {
                return $this->invalidAfterHandoff($authorization, $attempt, ContractRefusal::InvalidOutput);
            }

            return $this->validatedResponse($request, $authorization, $body, $attempt, $now);
        } catch (Throwable) {
            return $this->failedAfterHandoff($authorization, $attempt, ContractRefusal::ProviderOutcomeUnknown->value);
        }
    }

    private function endpointPort(): int
    {
        $port = parse_url((string) $this->endpoint, PHP_URL_PORT);

        return is_int($port) ? $port : 443;
    }

    /** @param array<string, mixed> $body */
    private function validatedResponse(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, array $body, ProviderAttemptEvidenceData $handoff, DateTimeImmutable $now): WebsiteMediaProviderResponseData
    {
        $signature = $body['signature'] ?? null;
        unset($body['signature']);
        if (! is_array($signature)
            || ! is_string($signature['key_identity'] ?? null)
            || ! is_string($signature['value'] ?? null)
            || ($body['schema_version'] ?? null) !== 2
            || ($body['provider_call_identity'] ?? null) !== $authorization->providerCallIdempotencyKey
            || ($body['idempotency_key_digest'] ?? null) !== $authorization->providerHeaderIdentity()->value
            || ($body['request_digest'] ?? null) !== $request->digest()
            || ($body['authorization_digest'] ?? null) !== $authorization->digest()
            || ($body['operation_identity'] ?? null) !== $authorization->operationIdentity
            || ($body['stage_identity'] ?? null) !== $authorization->stageIdentity
            || ($body['fencing_token'] ?? null) !== $authorization->fencingToken
            || ($body['provider_identity'] ?? null) !== $this->providerIdentity
            || ($body['model_identity'] ?? null) !== $this->modelIdentity
            || ($body['release_version'] ?? null) !== $this->releaseVersion
            || ($body['release_reference'] ?? null) !== $this->releaseReference) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::IdentityMismatch);
        }

        $issuedAtValue = $body['issued_at'] ?? null;
        try {
            $issuedAt = is_string($issuedAtValue) ? new DateTimeImmutable($issuedAtValue) : throw new InvalidArgumentException('Provider attestation issued_at is required.');
        } catch (Throwable) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::InvalidOutput);
        }

        if ($issuedAt > $now) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::InvalidOutput);
        }

        $receiptKey = $this->receiptKey($signature['key_identity'], $issuedAt);
        if (! $receiptKey instanceof WebsiteMediaSigningKeyData || ! hash_equals(hash_hmac('sha256', $this->canonicalJson($body), $receiptKey->secret), $signature['value'])) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::IdentityMismatch);
        }

        if (($body['moderation_verdict'] ?? null) !== WebsiteMediaModerationVerdict::Approved->value
            || ($body['moderation_policy_identity'] ?? null) !== $request->moderationPolicyIdentity
            || ($body['moderation_policy_digest'] ?? null) !== $request->moderationPolicyDigest) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::InvalidOutput);
        }

        $usagePayload = $this->object($body['usage'] ?? null);
        $assetsPayload = $body['assets'] ?? null;
        if ($usagePayload === null || ! is_array($assetsPayload) || ! array_is_list($assetsPayload)) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::InvalidOutput);
        }

        if ($assetsPayload === [] || count($assetsPayload) > $request->maxAssets || ! $this->assetsWithinAggregateBounds($assetsPayload, $request)) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::InvalidOutput);
        }

        try {
            $moderatedAssetManifestDigest = hash('sha256', $this->canonicalJson(['assets' => $assetsPayload, 'schema_version' => 1]));
            if (($body['moderated_asset_manifest_digest'] ?? null) !== $moderatedAssetManifestDigest) {
                throw new InvalidArgumentException('Moderated asset manifest digest is invalid.');
            }

            $attestation = new WebsiteMediaProviderAttestationData($body, $signature['key_identity'], $signature['value'], $issuedAt, (string) $this->providerIdentity, (string) $this->modelIdentity, (string) $this->releaseVersion, (string) $this->releaseReference, (string) $this->licensingPolicyIdentity, (string) $this->licensingPolicyDigest, $moderatedAssetManifestDigest);
            $providerReported = $usagePayload['provider_reported'] ?? null;
            if (! is_bool($providerReported)) {
                throw new InvalidArgumentException('Provider-reported usage evidence must be boolean.');
            }

            $usage = new MeasuredUsageData(
                $authorization->providerCallIdempotencyKey,
                $this->integer($usagePayload, 'request_count'),
                $this->integer($usagePayload, 'input_tokens'),
                $this->integer($usagePayload, 'output_tokens'),
                (string) $this->providerIdentity,
                (string) $this->modelIdentity,
                $this->string($body, 'provider_run_identity'),
                $this->string($usagePayload, 'metering_source'),
                $providerReported,
            );
            $reported = new ProviderAttemptEvidenceData($authorization->providerCallIdempotencyKey, 1, ProviderAttemptOutcome::Reported, RetryClassification::NotApplicable, $usage, null);
            $assets = array_map(fn (mixed $asset): WebsiteMediaAssetCandidateData => $this->asset($request, $asset, $now, $attestation), $assetsPayload);
            $verifier = new KeyringWebsiteMediaProviderAttestationVerifier($this->receiptKeys, (string) $this->providerIdentity, (string) $this->modelIdentity, (string) $this->releaseVersion, (string) $this->releaseReference);
            foreach ($assets as $asset) {
                if (! $verifier->verify($request, $authorization, $asset, $now)) {
                    throw new InvalidArgumentException('Provider attestation does not verify for an exact asset member.');
                }
            }

            return new WebsiteMediaProviderResponseData(
                ProviderExecutionResultData::validated($authorization->providerCallIdempotencyKey, $authorization->validatedOutputIdentity, $this->assetManifest($assets), $usage, [$reported]),
                $assets,
            );
        } catch (Throwable) {
            return $this->invalidAfterHandoff($authorization, $handoff, ContractRefusal::InvalidOutput);
        }
    }

    /** @param list<WebsiteMediaAssetCandidateData> $assets */
    private function assetManifest(array $assets): string
    {
        return $this->canonicalJson(['assets' => array_map(static fn (WebsiteMediaAssetCandidateData $asset): array => $asset->toCanonicalArray(), $assets), 'schema_version' => 2]);
    }

    private function asset(WebsiteMediaRequestData $request, mixed $payload, DateTimeImmutable $now, WebsiteMediaProviderAttestationData $attestation): WebsiteMediaAssetCandidateData
    {
        if (! is_array($payload) || ! is_string($payload['bytes_base64'] ?? null)) {
            throw new InvalidArgumentException('Provider asset payload is invalid.');
        }

        $bytes = base64_decode($payload['bytes_base64'], true);
        $image = is_string($bytes) ? @getimagesizefromstring($bytes) : false;
        $mime = is_array($image) ? $image['mime'] : null;
        if (! is_string($bytes) || $bytes === '' || ! is_array($image) || ! is_string($mime)
            || $mime !== ($payload['mime_type'] ?? null)
            || $image[0] !== ($payload['width'] ?? null)
            || $image[1] !== ($payload['height'] ?? null)
            || ! in_array($mime, $request->acceptedMimeTypes, true)
            || strlen($bytes) > $request->maxAssetBytes) {
            throw new InvalidArgumentException('Provider asset bytes do not match declared image evidence.');
        }

        $licenceIdentity = $this->string($payload, 'licence_identity');
        $licence = $this->licence($licenceIdentity);
        $attribution = isset($payload['attribution']) && is_string($payload['attribution']) ? $payload['attribution'] : null;
        if (! $licence instanceof WebsiteMediaLicencePolicyData || ! hash_equals($licence->termsDigest, $this->string($payload, 'licence_terms_digest'))
            || ! $licence->permits($request->jurisdiction, $attribution, $now)
            || ($payload['locale'] ?? null) !== $request->locale
            || ($payload['alt_text'] ?? null) !== $request->purpose
            || ($payload['usage_scope'] ?? null) !== 'commercial_website'
            || ($payload['moderation_verdict'] ?? null) !== WebsiteMediaModerationVerdict::Approved->value
            || ($payload['moderation_policy_identity'] ?? null) !== $request->moderationPolicyIdentity
            || ($payload['moderation_policy_digest'] ?? null) !== $request->moderationPolicyDigest) {
            throw new InvalidArgumentException('Provider asset licence or content policy is invalid.');
        }

        $provenanceIdentity = $this->string($payload, 'provenance_identity');
        $provenanceType = $this->string($payload, 'provenance_type');
        if (($request->acquisition->value === 'select' && ($provenanceType !== 'approved_source' || $provenanceIdentity !== $request->sourceAssetIdentity))
            || ($request->acquisition->value === 'generate' && $provenanceType !== 'provider_generated')) {
            throw new InvalidArgumentException('Provider asset provenance is invalid.');
        }

        return new WebsiteMediaAssetCandidateData($bytes, $mime, $image[0], $image[1], $provenanceType, $provenanceIdentity, $this->string($payload, 'rights_holder_identity'), $licenceIdentity, $licence->termsDigest, 'commercial_website', $request->locale, $request->purpose, $attribution, WebsiteMediaModerationVerdict::Approved, $request->moderationPolicyIdentity, $request->moderationPolicyDigest, $licence, $request->jurisdiction, $attestation);
    }

    /** @param list<mixed> $assets */
    private function assetsWithinAggregateBounds(array $assets, WebsiteMediaRequestData $request): bool
    {
        $maximumDecodedBytes = $request->maxAssets * $request->maxAssetBytes;
        $maximumEncodedBytes = (int) ceil($maximumDecodedBytes * 4 / 3) + (4 * $request->maxAssets);
        $encodedBytes = 0;
        $decodedBytes = 0;
        foreach ($assets as $asset) {
            if (! is_array($asset) || ! is_string($asset['bytes_base64'] ?? null)) {
                return false;
            }

            $encoded = $asset['bytes_base64'];
            $encodedBytes += strlen($encoded);
            $padding = str_ends_with($encoded, '==') ? 2 : (str_ends_with($encoded, '=') ? 1 : 0);
            $decodedBytes += max(0, intdiv(strlen($encoded) * 3, 4) - $padding);
            if ($encodedBytes > $maximumEncodedBytes || $decodedBytes > $maximumDecodedBytes || $encodedBytes > $this->maxResponseBytes) {
                return false;
            }
        }

        return true;
    }

    private function failedAfterHandoff(ProviderCallAuthorizationData $authorization, ProviderAttemptEvidenceData $handoff, string $code): WebsiteMediaProviderResponseData
    {
        return new WebsiteMediaProviderResponseData(ProviderExecutionResultData::failed($authorization->providerCallIdempotencyKey, $code, RetryClassification::Terminal, [$handoff], ContractRefusal::ProviderOutcomeUnknown), []);
    }

    private function invalidAfterHandoff(ProviderCallAuthorizationData $authorization, ProviderAttemptEvidenceData $handoff, ContractRefusal $refusal): WebsiteMediaProviderResponseData
    {
        return new WebsiteMediaProviderResponseData(ProviderExecutionResultData::failed($authorization->providerCallIdempotencyKey, $refusal->value, RetryClassification::Terminal, [$handoff], ContractRefusal::ProviderOutcomeUnknown), []);
    }

    private function refused(ProviderCallAuthorizationData $authorization, ContractRefusal $refusal, RetryClassification $retry): WebsiteMediaProviderResponseData
    {
        return new WebsiteMediaProviderResponseData(ProviderExecutionResultData::refused($authorization->providerCallIdempotencyKey, $refusal, $refusal->value, $retry), []);
    }

    /** @param array<string, mixed> $payload */
    private function canonicalJson(array $payload): string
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

    /** @param array<string, mixed> $payload */
    private function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (! is_string($value) || trim($value) === '') {
            throw new InvalidArgumentException("{$key} must be a non-empty string.");
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private function integer(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (! is_int($value) || $value < 0) {
            throw new InvalidArgumentException("{$key} must be a non-negative integer.");
        }

        return $value;
    }

    private function validIdentity(?string $identity): bool
    {
        return is_string($identity) && trim($identity) !== '';
    }

    private function validLicencePolicy(): bool
    {
        if ($this->approvedLicences === []) {
            return false;
        }

        return array_all($this->approvedLicences, fn ($licence): bool => $licence instanceof WebsiteMediaLicencePolicyData);
    }

    private function licence(string $identity): ?WebsiteMediaLicencePolicyData
    {
        foreach ($this->approvedLicences as $licence) {
            if ($licence instanceof WebsiteMediaLicencePolicyData && hash_equals($licence->identity, $identity)) {
                return $licence;
            }
        }

        return null;
    }

    private function licenceCatalogueDigest(): string
    {
        return hash('sha256', $this->canonicalJson(['entries' => array_map(static fn (WebsiteMediaLicencePolicyData $licence): array => $licence->toCanonicalArray(), $this->approvedLicences), 'schema_version' => 1]));
    }

    private function receiptKey(string $identity, DateTimeImmutable $now): ?WebsiteMediaSigningKeyData
    {
        foreach ($this->receiptKeys as $key) {
            if ($key instanceof WebsiteMediaSigningKeyData && hash_equals($key->identity, $identity) && $key->usableAt($now, false)) {
                return $key;
            }
        }

        return null;
    }

    /**
     * @param  list<WebsiteMediaSigningKeyData>  $keys
     * @return list<WebsiteMediaSigningKeyData>
     */
    private function uniqueSigningKeys(array $keys): array
    {
        $identities = [];
        foreach ($keys as $key) {
            if (! $key instanceof WebsiteMediaSigningKeyData || isset($identities[$key->identity])) {
                throw new InvalidArgumentException('Provider receipt key identities must be unique.');
            }

            $identities[$key->identity] = true;
        }

        return $keys;
    }

    /**
     * @param  list<WebsiteMediaLicencePolicyData>  $licences
     * @return list<WebsiteMediaLicencePolicyData>
     */
    private function uniqueSortedLicences(array $licences): array
    {
        $identities = [];
        foreach ($licences as $licence) {
            if (! $licence instanceof WebsiteMediaLicencePolicyData || isset($identities[$licence->identity])) {
                throw new InvalidArgumentException('Licence catalogue identities must be unique.');
            }

            $identities[$licence->identity] = true;
        }

        usort($licences, static fn (WebsiteMediaLicencePolicyData $left, WebsiteMediaLicencePolicyData $right): int => $left->identity <=> $right->identity);

        return $licences;
    }

    /** @return array<string, mixed>|null */
    private function object(mixed $value): ?array
    {
        if (! is_array($value) || array_is_list($value)) {
            return null;
        }

        $object = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                return null;
            }

            $object[$key] = $item;
        }

        return $object;
    }
}
