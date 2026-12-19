<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class WebsiteMediaProviderAttestationData extends CanonicalWebsiteMediaContract
{
    /** @param array<string, mixed> $signedPayload */
    public function __construct(
        public array $signedPayload,
        public string $signingKeyIdentity,
        public string $signature,
        public DateTimeImmutable $issuedAt,
        public string $providerIdentity,
        public string $modelIdentity,
        public string $releaseVersion,
        public string $releaseReference,
        public string $licensingPolicyIdentity,
        public string $licensingPolicyDigest,
        public string $moderatedAssetManifestDigest,
    ) {
        foreach (['signing_key_identity' => $signingKeyIdentity, 'provider_identity' => $providerIdentity, 'model_identity' => $modelIdentity, 'release_version' => $releaseVersion, 'release_reference' => $releaseReference, 'licensing_policy_identity' => $licensingPolicyIdentity] as $field => $value) {
            self::nonEmpty($value, $field);
        }

        self::digestValue($licensingPolicyDigest, 'licensing_policy_digest');
        self::digestValue($moderatedAssetManifestDigest, 'moderated_asset_manifest_digest');
        if (preg_match('/\A[a-f0-9]{64}\z/', $signature) !== 1) {
            throw new InvalidArgumentException('Provider attestation signature is invalid.');
        }

        foreach (['issued_at' => $issuedAt->format(DATE_ATOM), 'provider_identity' => $providerIdentity, 'model_identity' => $modelIdentity, 'release_version' => $releaseVersion, 'release_reference' => $releaseReference, 'licensing_policy_identity' => $licensingPolicyIdentity, 'licensing_policy_digest' => $licensingPolicyDigest, 'moderated_asset_manifest_digest' => $moderatedAssetManifestDigest] as $field => $expected) {
            if (($signedPayload[$field] ?? null) !== $expected) {
                throw new InvalidArgumentException("Provider attestation {$field} is not bound by its signed payload.");
            }
        }
    }

    public function signatureIsValid(string $secret): bool
    {
        return strlen($secret) >= 32 && hash_equals(hash_hmac('sha256', self::canonicalArrayJson($this->signedPayload), $secret), $this->signature);
    }

    public function envelopeDigest(): string
    {
        return hash('sha256', $this->envelopeCanonicalJson());
    }

    /** @return array<string, mixed> */
    public function envelopeCanonicalArray(): array
    {
        return ['schema_version' => 1, 'signature' => $this->signature, 'signing_key_identity' => $this->signingKeyIdentity, 'signed_payload' => $this->signedPayload];
    }

    public function envelopeCanonicalJson(): string
    {
        return self::canonicalArrayJson($this->envelopeCanonicalArray());
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return ['envelope_digest' => $this->envelopeDigest(), 'issued_at' => $this->issuedAt->format(DATE_ATOM), 'licensing_policy_digest' => $this->licensingPolicyDigest, 'licensing_policy_identity' => $this->licensingPolicyIdentity, 'model_identity' => $this->modelIdentity, 'moderated_asset_manifest_digest' => $this->moderatedAssetManifestDigest, 'provider_identity' => $this->providerIdentity, 'release_reference' => $this->releaseReference, 'release_version' => $this->releaseVersion, 'schema_version' => 2, 'signing_key_identity' => $this->signingKeyIdentity];
    }
}
