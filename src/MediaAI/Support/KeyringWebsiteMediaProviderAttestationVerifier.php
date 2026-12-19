<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaProviderAttestationData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaSigningKeyData;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class KeyringWebsiteMediaProviderAttestationVerifier implements WebsiteMediaProviderAttestationVerifier
{
    /** @var list<WebsiteMediaSigningKeyData> */
    private array $keys;

    /** @param list<WebsiteMediaSigningKeyData> $keys */
    public function __construct(
        array $keys,
        private string $providerIdentity,
        private string $modelIdentity,
        private string $releaseVersion,
        private string $releaseReference,
    ) {
        $identities = [];
        foreach ($keys as $key) {
            if (! $key instanceof WebsiteMediaSigningKeyData || isset($identities[$key->identity])) {
                throw new InvalidArgumentException('Provider attestation verifier key identities must be unique.');
            }

            $identities[$key->identity] = true;
        }

        $this->keys = $keys;
    }

    public function verify(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, WebsiteMediaAssetCandidateData|WebsiteMediaAssetEvidenceData $asset, DateTimeImmutable $now): bool
    {
        $attestation = $asset->providerAttestation;
        if (! $attestation instanceof WebsiteMediaProviderAttestationData || $attestation->issuedAt > $now
            || ! hash_equals($this->providerIdentity, $attestation->providerIdentity)
            || ! hash_equals($this->modelIdentity, $attestation->modelIdentity)
            || ! hash_equals($this->releaseVersion, $attestation->releaseVersion)
            || ! hash_equals($this->releaseReference, $attestation->releaseReference)
            || ! hash_equals($request->licensingPolicyIdentity, $attestation->licensingPolicyIdentity)
            || ! hash_equals($request->licensingPolicyDigest, $attestation->licensingPolicyDigest)) {
            return false;
        }

        $payload = $attestation->signedPayload;
        if (($payload['request_digest'] ?? null) !== $request->digest()
            || ($payload['authorization_digest'] ?? null) !== $authorization->digest()
            || ($payload['provider_call_identity'] ?? null) !== $authorization->providerCallIdempotencyKey
            || ($payload['operation_identity'] ?? null) !== $authorization->operationIdentity
            || ($payload['stage_identity'] ?? null) !== $authorization->stageIdentity
            || ($payload['fencing_token'] ?? null) !== $authorization->fencingToken) {
            return false;
        }

        $assets = $payload['assets'] ?? null;
        if (! is_array($assets) || ! array_is_list($assets)
            || ! hash_equals($attestation->moderatedAssetManifestDigest, hash('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson(['assets' => $assets, 'schema_version' => 1])))) {
            return false;
        }

        $member = false;
        foreach ($assets as $payloadAsset) {
            if (is_array($payloadAsset) && is_string($payloadAsset['bytes_base64'] ?? null)) {
                $bytes = base64_decode($payloadAsset['bytes_base64'], true);
                $assetDigest = $asset instanceof WebsiteMediaAssetCandidateData ? $asset->assetDigest() : $asset->assetDigest;
                if (is_string($bytes) && hash_equals($assetDigest, hash('sha256', $bytes))
                    && ($payloadAsset['mime_type'] ?? null) === $asset->mimeType
                    && ($payloadAsset['width'] ?? null) === $asset->width
                    && ($payloadAsset['height'] ?? null) === $asset->height
                    && ($payloadAsset['provenance_type'] ?? null) === $asset->provenanceType
                    && ($payloadAsset['provenance_identity'] ?? null) === $asset->provenanceIdentity
                    && ($payloadAsset['rights_holder_identity'] ?? null) === $asset->rightsHolderIdentity
                    && ($payloadAsset['licence_identity'] ?? null) === $asset->licenceIdentity
                    && ($payloadAsset['licence_terms_digest'] ?? null) === $asset->licenceTermsDigest
                    && ($payloadAsset['usage_scope'] ?? null) === $asset->usageScope
                    && ($payloadAsset['locale'] ?? null) === $asset->locale
                    && ($payloadAsset['alt_text'] ?? null) === $asset->altText
                    && ($payloadAsset['attribution'] ?? null) === $asset->attribution
                    && ($payloadAsset['moderation_verdict'] ?? null) === $asset->moderationVerdict->value
                    && ($payloadAsset['moderation_policy_identity'] ?? null) === $asset->moderationPolicyIdentity
                    && ($payloadAsset['moderation_policy_digest'] ?? null) === $asset->moderationPolicyDigest) {
                    $member = true;
                    break;
                }
            }
        }

        $key = $this->key($attestation->signingKeyIdentity, $attestation->issuedAt);

        return $member && $key instanceof WebsiteMediaSigningKeyData && $attestation->signatureIsValid($key->secret);
    }

    private function key(string $identity, DateTimeImmutable $issuedAt): ?WebsiteMediaSigningKeyData
    {
        foreach ($this->keys as $key) {
            if (hash_equals($key->identity, $identity) && ! $key->revoked && $key->usableAt($issuedAt, false)) {
                return $key;
            }
        }

        return null;
    }
}
