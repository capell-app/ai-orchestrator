<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class WebsiteMediaSigningKeyData
{
    public function __construct(
        public string $identity,
        public string $secret,
        public bool $active,
        public bool $revoked,
        public DateTimeImmutable $validFrom,
        public ?DateTimeImmutable $validUntil,
    ) {
        if (trim($identity) === '' || strlen($secret) < 32 || ($validUntil instanceof DateTimeImmutable && $validUntil <= $validFrom)) {
            throw new InvalidArgumentException('Website Media signing key configuration is invalid.');
        }
    }

    public function usableAt(DateTimeImmutable $now, bool $requireActive): bool
    {
        return trim($this->identity) !== '' && strlen($this->secret) >= 32
            && ! $this->revoked && (! $requireActive || $this->active)
            && $now >= $this->validFrom && (! $this->validUntil instanceof DateTimeImmutable || $now < $this->validUntil);
    }
}
