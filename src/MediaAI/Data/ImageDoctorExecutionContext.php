<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

final readonly class ImageDoctorExecutionContext
{
    public function __construct(
        public int $mediaId,
        public string $mediaUuid,
        public string $ownerType,
        public int|string $ownerKey,
        public int|string|null $siteKey,
        public string $sourceDigest,
        public string $actorClass,
        public int|string $actorKey,
    ) {}
}
