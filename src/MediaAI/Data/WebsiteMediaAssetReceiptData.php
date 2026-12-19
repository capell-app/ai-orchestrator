<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class WebsiteMediaAssetReceiptData extends CanonicalWebsiteMediaContract
{
    public function __construct(
        public WebsiteMediaAssetEvidenceData $asset,
        public string $storageReference,
        public string $requestIdentity,
        public string $requestDigest,
        public string $operationIdentity,
        public string $stageIdentity,
        public int $fencingToken,
        public string $providerCallIdentity,
        public string $providerExecutionDigest,
        public string $signingKeyIdentity,
        public string $signature,
        public DateTimeImmutable $issuedAt = new DateTimeImmutable('1970-01-01T00:00:00+00:00'),
    ) {
        foreach (['storage_reference' => $storageReference, 'request_identity' => $requestIdentity, 'operation_identity' => $operationIdentity, 'stage_identity' => $stageIdentity, 'provider_call_identity' => $providerCallIdentity, 'signing_key_identity' => $signingKeyIdentity] as $field => $value) {
            self::nonEmpty($value, $field);
        }

        self::digestValue($requestDigest, 'request_digest');
        self::digestValue($providerExecutionDigest, 'provider_execution_digest');
        if ($fencingToken < 1 || preg_match('/^[a-f0-9]{64}$/', $signature) !== 1 || ! hash_equals($asset->assetIdentity, $storageReference)) {
            throw new InvalidArgumentException('Website media asset receipt identity or signature is invalid.');
        }
    }

    /** @return array<string, mixed> */
    public function unsignedCanonicalArray(): array
    {
        return ['asset' => $this->asset->toCanonicalArray(), 'fencing_token' => $this->fencingToken, 'issued_at' => $this->issuedAt->format(DATE_ATOM), 'operation_identity' => $this->operationIdentity, 'provider_call_identity' => $this->providerCallIdentity, 'provider_execution_digest' => $this->providerExecutionDigest, 'request_digest' => $this->requestDigest, 'request_identity' => $this->requestIdentity, 'schema_version' => 2, 'signing_key_identity' => $this->signingKeyIdentity, 'stage_identity' => $this->stageIdentity, 'storage_reference' => $this->storageReference];
    }

    public function signatureIsValid(string $signingSecret): bool
    {
        return $signingSecret !== '' && hash_equals(hash_hmac('sha256', self::canonicalArrayJson($this->unsignedCanonicalArray()), $signingSecret), $this->signature);
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return [...$this->unsignedCanonicalArray(), 'signature' => $this->signature];
    }
}
