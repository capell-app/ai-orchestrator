<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\MediaAI\Contracts\WebsiteMediaAssetRepository;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaAssetCandidateData;
use Capell\MediaAI\Data\WebsiteMediaAssetEvidenceData;
use Capell\MediaAI\Data\WebsiteMediaAssetReceiptData;
use Capell\MediaAI\Data\WebsiteMediaProviderAttestationData;
use Capell\MediaAI\Data\WebsiteMediaRequestData;
use Capell\MediaAI\Data\WebsiteMediaSigningKeyData;
use Carbon\CarbonImmutable;
use DateTimeImmutable;
use Illuminate\Filesystem\FilesystemManager;
use RuntimeException;
use Throwable;

final readonly class FilesystemWebsiteMediaAssetRepository implements WebsiteMediaAssetRepository
{
    /** @var list<WebsiteMediaSigningKeyData> */
    private array $signingKeys;

    /** @param list<WebsiteMediaSigningKeyData> $signingKeys */
    public function __construct(
        private FilesystemManager $filesystems,
        private string $disk,
        private string $prefix,
        private string $activeSigningKeyIdentity,
        array $signingKeys,
    ) {
        $identities = [];
        foreach ($signingKeys as $key) {
            if (! $key instanceof WebsiteMediaSigningKeyData || isset($identities[$key->identity])) {
                throw new RuntimeException('Website Media signing key identities must be unique.');
            }

            $identities[$key->identity] = true;
        }

        $this->signingKeys = array_values($signingKeys);
    }

    public function available(?DateTimeImmutable $now = null): bool
    {
        return $this->activeSigningKey($now ?? CarbonImmutable::now()) instanceof WebsiteMediaSigningKeyData;
    }

    public function persist(WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, ProviderExecutionResultData $execution, WebsiteMediaAssetCandidateData $asset, DateTimeImmutable $now): WebsiteMediaAssetReceiptData
    {
        if (! $this->available($now)) {
            throw new RuntimeException('Website Media repository release authority is unavailable.');
        }

        if ($execution->validatedOutputDigest === null || $execution->providerCallIdentity !== $authorization->providerCallIdempotencyKey) {
            throw new RuntimeException('Website Media repository execution authority does not match the authorized call.');
        }

        $digest = $asset->assetDigest();
        $extension = match ($asset->mimeType) {
            'image/avif' => 'avif',
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            default => throw new RuntimeException('Website Media repository refused an unsupported MIME type.'),
        };
        $storageReference = trim($this->prefix, '/') . '/assets/' . $digest . '.' . $extension;
        $storage = $this->filesystems->disk($this->disk);
        if ($storage->exists($storageReference)) {
            $storedBytes = $storage->get($storageReference);
            if (! is_string($storedBytes) || ! hash_equals($digest, hash('sha256', $storedBytes))) {
                throw new RuntimeException('Immutable Website Media asset storage conflicts with the approved digest.');
            }
        } elseif (! $storage->put($storageReference, $asset->bytes)) {
            throw new RuntimeException('Approved Website Media asset bytes could not be persisted.');
        }

        $signingKey = $this->activeSigningKey($now);
        if (! $signingKey instanceof WebsiteMediaSigningKeyData) {
            throw new RuntimeException('Website Media repository active signing authority is unavailable.');
        }

        $attestationReference = null;
        if ($asset->providerAttestation instanceof WebsiteMediaProviderAttestationData) {
            $attestationBytes = $asset->providerAttestation->envelopeCanonicalJson();
            $attestationReference = trim($this->prefix, '/') . '/provider-attestations/' . $asset->providerAttestation->envelopeDigest() . '.json';
            if ($storage->exists($attestationReference)) {
                $storedAttestation = $storage->get($attestationReference);
                if (! is_string($storedAttestation) || ! hash_equals($attestationBytes, $storedAttestation)) {
                    throw new RuntimeException('Immutable provider attestation conflicts with its signed envelope.');
                }
            } elseif (! $storage->put($attestationReference, $attestationBytes)) {
                throw new RuntimeException('Provider attestation envelope could not be persisted.');
            }
        }

        $evidence = new WebsiteMediaAssetEvidenceData($storageReference, $digest, $asset->sizeBytes(), $asset->mimeType, $asset->width, $asset->height, $asset->provenanceType, $asset->provenanceIdentity, $asset->rightsHolderIdentity, $asset->licenceIdentity, $asset->licenceTermsDigest, $asset->usageScope, $asset->locale, $asset->altText, $asset->attribution, $asset->moderationVerdict, $asset->moderationPolicyIdentity, $asset->moderationPolicyDigest, $asset->licencePolicy, $asset->jurisdiction, $asset->providerAttestation, $attestationReference);
        $unsigned = ['asset' => $evidence->toCanonicalArray(), 'fencing_token' => $authorization->fencingToken, 'issued_at' => $now->format(DATE_ATOM), 'operation_identity' => $authorization->operationIdentity, 'provider_call_identity' => $execution->providerCallIdentity, 'provider_execution_digest' => $execution->digest(), 'request_digest' => $request->digest(), 'request_identity' => $request->requestIdentity, 'schema_version' => 2, 'signing_key_identity' => $signingKey->identity, 'stage_identity' => $authorization->stageIdentity, 'storage_reference' => $storageReference];
        $receipt = new WebsiteMediaAssetReceiptData($evidence, $storageReference, $request->requestIdentity, $request->digest(), $authorization->operationIdentity, $authorization->stageIdentity, $authorization->fencingToken, $execution->providerCallIdentity, $execution->digest(), $signingKey->identity, hash_hmac('sha256', CanonicalWebsiteMediaContract::canonicalArrayJson($unsigned), $signingKey->secret), $now);
        $receiptBytes = $receipt->canonicalJson();
        $receiptReference = trim($this->prefix, '/') . '/receipts/' . hash('sha256', $receiptBytes) . '.json';
        if ($storage->exists($receiptReference)) {
            $storedReceipt = $storage->get($receiptReference);
            if (! is_string($storedReceipt) || ! hash_equals($receiptBytes, $storedReceipt)) {
                throw new RuntimeException('Immutable Website Media receipt storage conflicts with its signed evidence.');
            }
        } elseif (! $storage->put($receiptReference, $receiptBytes)) {
            throw new RuntimeException('Approved Website Media evidence receipt could not be persisted.');
        }

        return $receipt;
    }

    public function verify(WebsiteMediaAssetReceiptData $receipt, DateTimeImmutable $now): bool
    {
        $verificationKey = $this->verificationKey($receipt->signingKeyIdentity, $receipt->issuedAt, $now);
        if (! $verificationKey instanceof WebsiteMediaSigningKeyData || ! $receipt->signatureIsValid($verificationKey->secret)) {
            return false;
        }

        $storage = $this->filesystems->disk($this->disk);
        if (! $storage->exists($receipt->storageReference)) {
            return false;
        }

        $storedBytes = $storage->get($receipt->storageReference);

        if ($receipt->asset->providerAttestation instanceof WebsiteMediaProviderAttestationData) {
            $reference = $receipt->asset->providerAttestationReference;
            if (! is_string($reference) || ! $storage->exists($reference)) {
                return false;
            }

            $storedAttestation = $storage->get($reference);
            if (! is_string($storedAttestation) || ! hash_equals($receipt->asset->providerAttestation->envelopeCanonicalJson(), $storedAttestation)) {
                return false;
            }
        }

        return is_string($storedBytes)
            && strlen($storedBytes) === $receipt->asset->sizeBytes
            && hash_equals($receipt->asset->assetDigest, hash('sha256', $storedBytes));
    }

    public function load(string $receiptReference, WebsiteMediaRequestData $request, ProviderCallAuthorizationData $authorization, WebsiteMediaProviderAttestationVerifier $attestationVerifier, DateTimeImmutable $now): ?WebsiteMediaAssetReceiptData
    {
        try {
            $storage = $this->filesystems->disk($this->disk);
            $receiptBytes = $storage->get($receiptReference);
            if (! is_string($receiptBytes) || ! hash_equals(trim($this->prefix, '/') . '/receipts/' . hash('sha256', $receiptBytes) . '.json', $receiptReference)) {
                return null;
            }

            $receiptPayload = json_decode($receiptBytes, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($receiptPayload) || array_is_list($receiptPayload)) {
                return null;
            }

            $assetPayload = $receiptPayload['asset'] ?? null;
            if (! is_array($assetPayload)) {
                return null;
            }

            $attestationReference = $assetPayload['provider_attestation_reference'] ?? null;
            if (! is_string($attestationReference)) {
                return null;
            }

            $envelopeBytes = $storage->get($attestationReference);
            if (! is_string($envelopeBytes)) {
                return null;
            }

            $envelopePayload = json_decode($envelopeBytes, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($envelopePayload) || array_is_list($envelopePayload)) {
                return null;
            }

            $normalizedEnvelope = [];
            foreach ($envelopePayload as $key => $value) {
                if (! is_string($key)) {
                    return null;
                }

                $normalizedEnvelope[$key] = $value;
            }

            $receipt = WebsiteMediaV2ReceiptHydrator::hydrate($receiptPayload, $normalizedEnvelope);
            if (! $this->verify($receipt, $now) || ! $attestationVerifier->verify($request, $authorization, $receipt->asset, $now)) {
                return null;
            }

            return $receipt;
        } catch (Throwable) {
            return null;
        }
    }

    private function activeSigningKey(DateTimeImmutable $now): ?WebsiteMediaSigningKeyData
    {
        foreach ($this->signingKeys as $key) {
            if (hash_equals($key->identity, $this->activeSigningKeyIdentity) && $key->usableAt($now, true)) {
                return $key;
            }
        }

        return null;
    }

    private function verificationKey(string $identity, DateTimeImmutable $issuedAt, DateTimeImmutable $now): ?WebsiteMediaSigningKeyData
    {
        foreach ($this->signingKeys as $key) {
            if (hash_equals($key->identity, $identity) && ! $key->revoked && $key->usableAt($issuedAt, false) && $issuedAt <= $now) {
                return $key;
            }
        }

        return null;
    }
}
