<?php

declare(strict_types=1);

namespace Capell\MediaAI\Data;

use Capell\MediaAI\Support\CanonicalWebsiteMediaContract;
use DateTimeImmutable;
use InvalidArgumentException;

final readonly class WebsiteMediaLicencePolicyData extends CanonicalWebsiteMediaContract
{
    /** @var list<string> */
    public array $jurisdictions;

    /** @param list<string> $jurisdictions */
    public function __construct(
        public string $identity,
        public string $termsDigest,
        public bool $active,
        public bool $revoked,
        public DateTimeImmutable $validFrom,
        public ?DateTimeImmutable $validUntil,
        public bool $attributionRequired,
        array $jurisdictions,
    ) {
        $jurisdictions = array_values(array_unique($jurisdictions));
        sort($jurisdictions, SORT_STRING);
        $this->jurisdictions = $jurisdictions;
        self::nonEmpty($identity, 'licence_identity');
        self::digestValue($termsDigest, 'licence_terms_digest');
        if ($validUntil instanceof DateTimeImmutable && $validUntil <= $validFrom) {
            throw new InvalidArgumentException('Licence policy validity window is invalid.');
        }

        if ($this->jurisdictions === [] || array_filter($this->jurisdictions, static fn (mixed $value): bool => ! is_string($value) || trim($value) === '') !== []) {
            throw new InvalidArgumentException('Licence policy must declare valid jurisdictions.');
        }
    }

    public function permits(string $jurisdiction, ?string $attribution, DateTimeImmutable $now): bool
    {
        return $this->active && ! $this->revoked
            && $now >= $this->validFrom
            && (! $this->validUntil instanceof DateTimeImmutable || $now < $this->validUntil)
            && in_array($jurisdiction, $this->jurisdictions, true)
            && (! $this->attributionRequired || (is_string($attribution) && trim($attribution) !== ''));
    }

    /** @return array<string, mixed> */
    public function toCanonicalArray(): array
    {
        return ['active' => $this->active, 'attribution_required' => $this->attributionRequired, 'identity' => $this->identity, 'jurisdictions' => $this->jurisdictions, 'revoked' => $this->revoked, 'schema_version' => 1, 'terms_digest' => $this->termsDigest, 'valid_from' => $this->validFrom->format(DATE_ATOM), 'valid_until' => $this->validUntil?->format(DATE_ATOM)];
    }
}
