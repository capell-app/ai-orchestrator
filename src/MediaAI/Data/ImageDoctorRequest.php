<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use InvalidArgumentException;

final readonly class ImageDoctorRequest
{
    public const int MAX_INSTRUCTION_CHARACTERS = 4000;

    public const int MAX_INSTRUCTION_BYTES = 8000;

    /**
     * The canonical set of image operations a provider may be asked to perform.
     *
     * @var list<string>
     */
    public const array OPERATIONS = [
        'improve',
        'remove_background',
        'remove_object',
        'restore',
        'upscale',
    ];

    public string $operation;

    public string $instructions;

    public ?string $locale;

    public ?string $model;

    /** Stable for one dispatch and its retries; sent to the provider as its idempotency key. Not part of the digest. */
    public ?string $executionId;

    public function __construct(string $operation, string $instructions, ?string $locale = null, ?string $model = null, public bool $overwriteMetadata = false, ?string $executionId = null)
    {
        if (! in_array($operation, self::OPERATIONS, true)) {
            throw new InvalidArgumentException(
                sprintf('Unsupported image doctor operation [%s].', $operation),
            );
        }

        $normalizedInstructions = $this->normalizeInstructions($instructions);

        if ($this->containsForbiddenIntent($normalizedInstructions)) {
            throw new InvalidArgumentException('Image doctor instructions may not request filesystem, binary, publication, or preview-evidence operations.');
        }

        $this->operation = $operation;
        $this->instructions = $normalizedInstructions;
        $this->locale = $this->normalizeOptional($locale);
        $this->model = $this->normalizeOptional($model);
        $this->executionId = $executionId !== null && preg_match('/\A[A-Za-z0-9-]{1,128}\z/', $executionId) === 1 ? $executionId : null;
    }

    public function withExecutionId(string $executionId): self
    {
        return new self($this->operation, $this->instructions, $this->locale, $this->model, $this->overwriteMetadata, $executionId);
    }

    public function withLocale(?string $locale): self
    {
        return new self($this->operation, $this->instructions, $locale, $this->model, $this->overwriteMetadata, $this->executionId);
    }

    public function applicationDigest(ImageDoctorExecutionContext $context): string
    {
        return hash('sha256', json_encode([
            'context' => $context,
            'operation' => $this->operation,
            'instructions' => $this->instructions,
            'locale' => $this->locale,
            'model' => $this->model,
            ...($this->overwriteMetadata ? [] : ['overwrite_metadata' => false]),
        ], JSON_THROW_ON_ERROR));
    }

    private function containsForbiddenIntent(string $instructions): bool
    {
        return preg_match(
            '/(?:\b(?:base64|binary|filesystem|file\s*path)\b|(?:^|\s)(?:file:\/\/|\/[\w.-]|[a-z]:\\\\)|\b(?:publish\w*|deploy\w*|go\s+live)\b|\b(?:fabricat\w*|claim|prove|evidence)\b.{0,40}\b(?:preview|screenshot)\b|\b(?:preview|screenshot)\b.{0,40}\b(?:fabricat\w*|claim|prove|evidence)\b)/iu',
            $instructions,
        ) === 1;
    }

    private function normalizeInstructions(string $instructions): string
    {
        if (! mb_check_encoding($instructions, 'UTF-8')) {
            throw new InvalidArgumentException('Image doctor instructions must be valid UTF-8.');
        }

        $normalized = preg_replace('/[\p{Cc}\p{Cf}]+/u', ' ', $instructions);
        $normalized = is_string($normalized) ? preg_replace('/\s+/u', ' ', $normalized) : null;

        if (! is_string($normalized) || ($normalized = trim($normalized)) === '') {
            throw new InvalidArgumentException('Image doctor instructions may not be empty.');
        }

        if (mb_strlen($normalized) > self::MAX_INSTRUCTION_CHARACTERS || strlen($normalized) > self::MAX_INSTRUCTION_BYTES) {
            throw new InvalidArgumentException('Image doctor instructions exceed the supported size.');
        }

        return $normalized;
    }

    private function normalizeOptional(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }

        $normalized = trim($value);

        return $normalized !== '' ? $normalized : null;
    }
}
