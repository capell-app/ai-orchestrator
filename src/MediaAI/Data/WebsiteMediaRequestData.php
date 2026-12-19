<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\MediaAI\Enums\WebsiteMediaAcquisition;
use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use InvalidArgumentException;

final readonly class WebsiteMediaRequestData extends CanonicalWebsiteMediaContract
{
    private const array MIME_TYPES = ['image/avif', 'image/jpeg', 'image/png', 'image/webp'];

    /** @param list<string> $acceptedMimeTypes */
    public function __construct(
        public string $requestIdentity,
        public WebsiteMediaAcquisition $acquisition,
        public string $purpose,
        public ?string $sourceAssetIdentity,
        public array $acceptedMimeTypes,
        public int $maxAssets,
        public int $maxAssetBytes,
        public string $locale,
        public string $licensingPolicyIdentity,
        public string $licensingPolicyDigest,
        public string $moderationPolicyIdentity = 'legacy-unmoderated-v1',
        public string $moderationPolicyDigest = 'eb677022ebdd09e71dbf4d6277e0192b27727be75e189fbb39b7ede53d78039c',
        public string $jurisdiction = 'legacy-unspecified',
    ) {
        self::nonEmpty($requestIdentity, 'request_identity');
        self::nonEmpty($purpose, 'purpose');
        self::nonEmpty($locale, 'locale');
        self::nonEmpty($licensingPolicyIdentity, 'licensing_policy_identity');
        self::digestValue($licensingPolicyDigest, 'licensing_policy_digest');
        self::nonEmpty($moderationPolicyIdentity, 'moderation_policy_identity');
        self::digestValue($moderationPolicyDigest, 'moderation_policy_digest');
        self::nonEmpty($jurisdiction, 'jurisdiction');
        if ($acceptedMimeTypes === [] || array_diff($acceptedMimeTypes, self::MIME_TYPES) !== []) {
            throw new InvalidArgumentException('Website media request contains an unsupported MIME type.');
        }

        if ($maxAssets < 1 || $maxAssets > 20 || $maxAssetBytes < 1 || $maxAssetBytes > 25_000_000) {
            throw new InvalidArgumentException('Website media request exceeds its bounded asset allowance.');
        }

        if (($acquisition === WebsiteMediaAcquisition::Select) !== ($sourceAssetIdentity !== null && trim($sourceAssetIdentity) !== '')) {
            throw new InvalidArgumentException('Selection requests require one approved source asset identity; generation requests forbid it.');
        }

        if (preg_match('/(?:<\?(?:php)?|<script\b|\b(?:eval|exec|system|shell_exec)\s*\()/iu', $purpose) === 1) {
            throw new InvalidArgumentException('Website media requests may not contain executable source.');
        }
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return ['accepted_mime_types' => $this->acceptedMimeTypes, 'acquisition' => $this->acquisition->value, 'jurisdiction' => $this->jurisdiction, 'licensing_policy_digest' => $this->licensingPolicyDigest, 'licensing_policy_identity' => $this->licensingPolicyIdentity, 'locale' => $this->locale, 'max_asset_bytes' => $this->maxAssetBytes, 'max_assets' => $this->maxAssets, 'moderation_policy_digest' => $this->moderationPolicyDigest, 'moderation_policy_identity' => $this->moderationPolicyIdentity, 'purpose' => $this->purpose, 'request_identity' => $this->requestIdentity, 'schema_version' => 2, 'source_asset_identity' => $this->sourceAssetIdentity];
    }
}
