<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

final readonly class ImageDoctorResult
{
    public function __construct(
        public bool $successful,
        public ?string $message = null,
        public ?string $altText = null,
        public ?string $caption = null,
        public ?string $imageContents = null,
        public ?string $imageBase64 = null,
        public ?string $imageMimeType = null,
        public ?string $imageFileName = null,
        // False once a paid provider may have received the request: retrying could be a second charge.
        public bool $retryable = true,
    ) {}

    public static function success(
        ?string $message = null,
        ?string $imageContents = null,
        ?string $imageBase64 = null,
        ?string $imageMimeType = null,
        ?string $imageFileName = null,
    ): self {
        return new self(
            successful: true,
            message: $message,
            imageContents: $imageContents,
            imageBase64: $imageBase64,
            imageMimeType: $imageMimeType,
            imageFileName: $imageFileName,
        );
    }

    public static function failure(?string $message = null, bool $retryable = true): self
    {
        return new self(false, $message, retryable: $retryable);
    }
}
