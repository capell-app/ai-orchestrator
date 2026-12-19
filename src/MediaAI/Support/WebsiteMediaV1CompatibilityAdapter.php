<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\AIOrchestrator\Data\Ai\UsableVersionAttachmentData;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaResultData;
use Capell\MediaAI\Enums\WebsiteMediaAcquisition;
use Capell\MediaAI\Enums\WebsiteMediaContractRefusal;
use InvalidArgumentException;

final class WebsiteMediaV1CompatibilityAdapter
{
    /** @param array<string, mixed> $payload */
    public static function request(array $payload): WebsiteMediaRequestData
    {
        if (($payload['schema_version'] ?? null) !== 1) {
            throw new InvalidArgumentException('Only Website Media request schema v1 can be upgraded by this adapter.');
        }

        return new WebsiteMediaRequestData(
            self::string($payload, 'request_identity'),
            WebsiteMediaAcquisition::from(self::string($payload, 'acquisition')),
            self::string($payload, 'purpose'),
            is_string($payload['source_asset_identity'] ?? null) ? $payload['source_asset_identity'] : null,
            self::stringList($payload, 'accepted_mime_types'),
            self::integer($payload, 'max_assets'),
            self::integer($payload, 'max_asset_bytes'),
            self::string($payload, 'locale'),
            self::string($payload, 'licensing_policy_identity'),
            self::string($payload, 'licensing_policy_digest'),
        );
    }

    /** @param array<string, mixed> $payload */
    public static function evidence(array $payload): WebsiteMediaAssetEvidenceData
    {
        self::v1($payload, 'evidence');

        return new WebsiteMediaAssetEvidenceData(self::string($payload, 'asset_identity'), self::string($payload, 'asset_digest'), self::integer($payload, 'size_bytes'), self::string($payload, 'mime_type'), self::integer($payload, 'width'), self::integer($payload, 'height'), self::string($payload, 'provenance_type'), self::string($payload, 'provenance_identity'), self::string($payload, 'rights_holder_identity'), self::string($payload, 'licence_identity'), self::string($payload, 'licence_terms_digest'), self::string($payload, 'usage_scope'), self::string($payload, 'locale'), self::string($payload, 'alt_text'), is_string($payload['attribution'] ?? null) ? $payload['attribution'] : null);
    }

    /** @param array<string, mixed> $payload */
    public static function result(array $payload): WebsiteMediaResultData
    {
        self::v1($payload, 'result');
        $assetsPayload = $payload['assets'] ?? null;
        if (! is_array($assetsPayload) || ! array_is_list($assetsPayload)) {
            throw new InvalidArgumentException('v1 result assets must be a list.');
        }

        $attachmentPayload = $payload['attachment'] ?? null;

        return new WebsiteMediaResultData(
            ($payload['validated'] ?? false) === true,
            WebsiteMediaContractRefusal::from(self::string($payload, 'refusal')),
            RetryClassification::from(self::string($payload, 'retry_classification')),
            self::string($payload, 'request_digest'),
            is_string($payload['provider_call_identity'] ?? null) ? $payload['provider_call_identity'] : null,
            is_string($payload['provider_execution_digest'] ?? null) ? $payload['provider_execution_digest'] : null,
            array_map(static fn (mixed $asset): WebsiteMediaAssetEvidenceData => self::evidence(self::object($asset, 'v1 result asset')), $assetsPayload),
            is_array($attachmentPayload) ? UsableVersionAttachmentData::fromCanonicalArray(self::object($attachmentPayload, 'v1 result attachment')) : null,
        );
    }

    /** @param array<string, mixed> $envelope */
    public static function providerResponseSignatureIsValid(array $envelope, string $expectedKeyIdentity, string $secret): bool
    {
        self::v1($envelope, 'provider response');
        $signature = $envelope['signature'] ?? null;
        unset($envelope['signature']);

        return is_array($signature) && ($signature['key_identity'] ?? null) === $expectedKeyIdentity && is_string($signature['value'] ?? null)
            && hash_equals(hash_hmac('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson($envelope), $secret), $signature['value']);
    }

    /**
     * @param  array<string, mixed>  $envelope
     * @return array<string, mixed>
     */
    public static function providerResponse(array $envelope, string $expectedKeyIdentity, string $secret): array
    {
        if (! self::providerResponseSignatureIsValid($envelope, $expectedKeyIdentity, $secret)) {
            throw new InvalidArgumentException('Signed Website Media provider response v1 is invalid.');
        }

        return $envelope;
    }

    /** @param array<string, mixed> $receipt */
    public static function receiptSignatureIsValid(array $receipt, string $secret): bool
    {
        self::v1($receipt, 'receipt');
        $signature = $receipt['signature'] ?? null;
        unset($receipt['signature']);

        return is_string($signature) && hash_equals(hash_hmac('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson($receipt), $secret), $signature);
    }

    /**
     * @param  array<string, mixed>  $receipt
     * @return array<string, mixed>
     */
    public static function receipt(array $receipt, string $secret): array
    {
        if (! self::receiptSignatureIsValid($receipt, $secret)) {
            throw new InvalidArgumentException('Signed Website Media receipt v1 is invalid.');
        }

        $asset = $receipt['asset'] ?? null;
        self::evidence(self::object($asset, 'Signed Website Media receipt v1 asset evidence'));

        return $receipt;
    }

    /** @param array<string, mixed> $payload */
    private static function v1(array $payload, string $kind): void
    {
        if (($payload['schema_version'] ?? null) !== 1) {
            throw new InvalidArgumentException("Only Website Media {$kind} schema v1 is accepted by this compatibility reader.");
        }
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

    /**
     * @param  array<string, mixed>  $payload
     * @return list<string>
     */
    private static function stringList(array $payload, string $key): array
    {
        $value = $payload[$key] ?? null;
        if (! is_array($value) || ! array_is_list($value) || array_filter($value, static fn (mixed $item): bool => ! is_string($item)) !== []) {
            throw new InvalidArgumentException("{$key} must be a list of strings.");
        }

        return $value;
    }

    /** @return array<string, mixed> */
    private static function object(mixed $value, string $kind): array
    {
        if (! is_array($value) || array_is_list($value)) {
            throw new InvalidArgumentException("{$kind} must be an object.");
        }

        $object = [];
        foreach ($value as $key => $item) {
            if (! is_string($key)) {
                throw new InvalidArgumentException("{$kind} must use string keys.");
            }

            $object[$key] = $item;
        }

        return $object;
    }
}
