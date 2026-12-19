<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaAssetReceiptData;
use Capell\MediaAI\Data\WebsiteMediaLicencePolicyData;
use Capell\MediaAI\Data\WebsiteMediaProviderAttestationData;
use Capell\MediaAI\Enums\WebsiteMediaModerationVerdict;
use DateTimeImmutable;
use InvalidArgumentException;

final class WebsiteMediaV2ReceiptHydrator
{
    /**
     * @param  array<string, mixed>  $receipt
     * @param  array<string, mixed>  $envelope
     */
    public static function hydrate(array $receipt, array $envelope): WebsiteMediaAssetReceiptData
    {
        self::schema($receipt, 2, 'receipt');
        self::schema($envelope, 1, 'provider envelope');
        $asset = self::object($receipt, 'asset');
        self::schema($asset, 2, 'asset evidence');
        $attestationMetadata = self::object($asset, 'provider_attestation');
        $signedPayload = self::object($envelope, 'signed_payload');
        if (! hash_equals(self::string($attestationMetadata, 'envelope_digest'), hash('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson($envelope)))) {
            throw new InvalidArgumentException('Stored provider envelope digest does not match receipt evidence.');
        }

        $attestation = new WebsiteMediaProviderAttestationData(
            $signedPayload,
            self::string($envelope, 'signing_key_identity'),
            self::string($envelope, 'signature'),
            new DateTimeImmutable(self::string($attestationMetadata, 'issued_at')),
            self::string($attestationMetadata, 'provider_identity'),
            self::string($attestationMetadata, 'model_identity'),
            self::string($attestationMetadata, 'release_version'),
            self::string($attestationMetadata, 'release_reference'),
            self::string($attestationMetadata, 'licensing_policy_identity'),
            self::string($attestationMetadata, 'licensing_policy_digest'),
            self::string($attestationMetadata, 'moderated_asset_manifest_digest'),
        );
        $licencePayload = self::object($asset, 'licence_policy');
        $jurisdictions = $licencePayload['jurisdictions'] ?? null;
        if (! is_array($jurisdictions) || ! array_is_list($jurisdictions)) {
            throw new InvalidArgumentException('Stored licence jurisdictions are invalid.');
        }

        $jurisdictions = array_values(array_filter(
            $jurisdictions,
            is_string(...),
        ));
        $licence = new WebsiteMediaLicencePolicyData(self::string($licencePayload, 'identity'), self::string($licencePayload, 'terms_digest'), self::boolean($licencePayload, 'active'), self::boolean($licencePayload, 'revoked'), new DateTimeImmutable(self::string($licencePayload, 'valid_from')), is_string($licencePayload['valid_until'] ?? null) ? new DateTimeImmutable($licencePayload['valid_until']) : null, self::boolean($licencePayload, 'attribution_required'), $jurisdictions);
        $evidence = new WebsiteMediaAssetEvidenceData(self::string($asset, 'asset_identity'), self::string($asset, 'asset_digest'), self::integer($asset, 'size_bytes'), self::string($asset, 'mime_type'), self::integer($asset, 'width'), self::integer($asset, 'height'), self::string($asset, 'provenance_type'), self::string($asset, 'provenance_identity'), self::string($asset, 'rights_holder_identity'), self::string($asset, 'licence_identity'), self::string($asset, 'licence_terms_digest'), self::string($asset, 'usage_scope'), self::string($asset, 'locale'), self::string($asset, 'alt_text'), is_string($asset['attribution'] ?? null) ? $asset['attribution'] : null, WebsiteMediaModerationVerdict::from(self::string($asset, 'moderation_verdict')), self::string($asset, 'moderation_policy_identity'), self::string($asset, 'moderation_policy_digest'), $licence, self::string($asset, 'jurisdiction'), $attestation, self::string($asset, 'provider_attestation_reference'));

        return new WebsiteMediaAssetReceiptData($evidence, self::string($receipt, 'storage_reference'), self::string($receipt, 'request_identity'), self::string($receipt, 'request_digest'), self::string($receipt, 'operation_identity'), self::string($receipt, 'stage_identity'), self::integer($receipt, 'fencing_token'), self::string($receipt, 'provider_call_identity'), self::string($receipt, 'provider_execution_digest'), self::string($receipt, 'signing_key_identity'), self::string($receipt, 'signature'), new DateTimeImmutable(self::string($receipt, 'issued_at')));
    }

    /** @param array<string, mixed> $payload */
    private static function schema(array $payload, int $version, string $kind): void
    {
        if (($payload['schema_version'] ?? null) !== $version) {
            throw new InvalidArgumentException("Stored Website Media {$kind} schema is unsupported.");
        }
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private static function object(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;
        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException("{$key} must be an object.");
        }

        $object = [];
        foreach ($value as $objectKey => $item) {
            if (! is_string($objectKey)) {
                throw new InvalidArgumentException("{$key} must use string keys.");
            }

            $object[$objectKey] = $item;
        }

        return $object;
    }

    /** @param array<string, mixed> $payload */
    private static function string(array $payload, string $key): string
    {
        $value = $payload[$key] ?? null;
        if (! is_string($value)) {
            throw new InvalidArgumentException("{$key} must be a string.");
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function integer(array $payload, string $key): int
    {
        $value = $payload[$key] ?? null;
        if (! is_int($value)) {
            throw new InvalidArgumentException("{$key} must be an integer.");
        }

        return $value;
    }

    /** @param array<string, mixed> $payload */
    private static function boolean(array $payload, string $key): bool
    {
        $value = $payload[$key] ?? null;
        if (! is_bool($value)) {
            throw new InvalidArgumentException("{$key} must be boolean.");
        }

        return $value;
    }
}
