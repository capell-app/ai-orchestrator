<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\MediaAI\Enums\WebsiteMediaModerationVerdict;
use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use InvalidArgumentException;

final readonly class WebsiteMediaAssetEvidenceData extends CanonicalWebsiteMediaContract
{
    public function __construct(
        public string $assetIdentity,
        public string $assetDigest,
        public int $sizeBytes,
        public string $mimeType,
        public int $width,
        public int $height,
        public string $provenanceType,
        public string $provenanceIdentity,
        public string $rightsHolderIdentity,
        public string $licenceIdentity,
        public string $licenceTermsDigest,
        public string $usageScope,
        public string $locale,
        public string $altText,
        public ?string $attribution,
        public WebsiteMediaModerationVerdict $moderationVerdict = WebsiteMediaModerationVerdict::Approved,
        public string $moderationPolicyIdentity = 'legacy-unmoderated-v1',
        public string $moderationPolicyDigest = 'eb677022ebdd09e71dbf4d6277e0192b27727be75e189fbb39b7ede53d78039c',
        public ?WebsiteMediaLicencePolicyData $licencePolicy = null,
        public string $jurisdiction = 'legacy-unspecified',
        public ?WebsiteMediaProviderAttestationData $providerAttestation = null,
        public ?string $providerAttestationReference = null,
    ) {
        foreach (['asset_identity' => $assetIdentity, 'mime_type' => $mimeType, 'provenance_type' => $provenanceType, 'provenance_identity' => $provenanceIdentity, 'rights_holder_identity' => $rightsHolderIdentity, 'licence_identity' => $licenceIdentity, 'usage_scope' => $usageScope, 'locale' => $locale, 'alt_text' => $altText] as $field => $value) {
            self::nonEmpty($value, $field);
        }

        self::digestValue($assetDigest, 'asset_digest');
        self::digestValue($licenceTermsDigest, 'licence_terms_digest');
        self::nonEmpty($moderationPolicyIdentity, 'moderation_policy_identity');
        self::digestValue($moderationPolicyDigest, 'moderation_policy_digest');
        if ($sizeBytes < 1 || $width < 1 || $height < 1) {
            throw new InvalidArgumentException('Website media dimensions and size must be positive.');
        }
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return ['alt_text' => $this->altText, 'asset_digest' => $this->assetDigest, 'asset_identity' => $this->assetIdentity, 'attribution' => $this->attribution, 'height' => $this->height, 'jurisdiction' => $this->jurisdiction, 'licence_identity' => $this->licenceIdentity, 'licence_policy' => $this->licencePolicy?->toCanonicalArray(), 'licence_terms_digest' => $this->licenceTermsDigest, 'locale' => $this->locale, 'mime_type' => $this->mimeType, 'moderation_policy_digest' => $this->moderationPolicyDigest, 'moderation_policy_identity' => $this->moderationPolicyIdentity, 'moderation_verdict' => $this->moderationVerdict->value, 'provenance_identity' => $this->provenanceIdentity, 'provenance_type' => $this->provenanceType, 'provider_attestation' => $this->providerAttestation?->toCanonicalArray(), 'provider_attestation_reference' => $this->providerAttestationReference, 'rights_holder_identity' => $this->rightsHolderIdentity, 'schema_version' => 2, 'size_bytes' => $this->sizeBytes, 'usage_scope' => $this->usageScope, 'width' => $this->width];
    }
}
