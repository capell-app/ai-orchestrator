<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

final readonly class ImageDoctorAppliedOutputData
{
    /** @param list<string> $metadataFields */
    public function __construct(
        public int $sourceMediaId,
        public int $resultMediaId,
        public array $metadataFields,
        public string $operation,
    ) {}

    public function isGenerated(): bool
    {
        return $this->sourceMediaId !== $this->resultMediaId;
    }
}
