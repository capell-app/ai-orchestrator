<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use InvalidArgumentException;
use JsonException;

abstract readonly class CanonicalWebsiteMediaContract
{
    /** @return array<string, mixed> */
    abstract public function toCanonicalArray(): array;

    /** @param array<string, mixed> $value */
    final public static function canonicalArrayJson(array $value): string
    {
        try {
            return json_encode(self::sort($value), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        } catch (JsonException $jsonException) {
            throw new InvalidArgumentException('Website media evidence cannot be canonically encoded.', $jsonException->getCode(), previous: $jsonException);
        }
    }

    final public function canonicalJson(): string
    {
        return self::canonicalArrayJson($this->toCanonicalArray());
    }

    final public function digest(): string
    {
        return hash('sha256', $this->canonicalJson());
    }

    protected static function nonEmpty(string $value, string $field): void
    {
        if (trim($value) === '') {
            throw new InvalidArgumentException("{$field} must not be empty.");
        }
    }

    protected static function digestValue(string $value, string $field): void
    {
        if (preg_match('/^[a-f0-9]{64}$/', $value) !== 1) {
            throw new InvalidArgumentException("{$field} must be a SHA-256 digest.");
        }
    }

    /** @param array<array-key, mixed> $value
     * @return array<array-key, mixed>
     */
    private static function sort(array $value): array
    {
        if (! array_is_list($value)) {
            ksort($value, SORT_STRING);
        }

        foreach ($value as $key => $item) {
            if (is_array($item)) {
                $value[$key] = self::sort($item);
            }
        }

        return $value;
    }
}
