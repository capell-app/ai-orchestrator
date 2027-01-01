<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

/**
 * Claude refuses a whole request when its JSON Schema uses a rule it does not support, and an object has to name all of
 * its properties. Only what its page lists as supported passes here:
 * https://platform.claude.com/docs/en/build-with-claude/structured-outputs/schema-rules, read on 29 December 2026.
 */
final class ClaudeSchema
{
    private const array RULES = ['type', 'title', 'description', 'properties', 'required', 'additionalProperties', 'items', 'enum', 'const', 'minItems', 'minLength', 'maxLength'];

    /** @param array<array-key, mixed> $schema */
    public static function isSupported(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        if (array_diff(array_keys($schema), self::RULES) !== [] || ! is_string($type)) {
            return false;
        }

        if ($type === 'object') {
            $properties = $schema['properties'] ?? null;

            return ($schema['additionalProperties'] ?? null) === false
                && is_array($properties)
                && array_all($properties, static fn (mixed $property): bool => is_array($property) && self::isSupported($property));
        }

        if ($type === 'array') {
            return in_array($schema['minItems'] ?? 0, [0, 1], true)
                && is_array($schema['items'] ?? null)
                && self::isSupported($schema['items']);
        }

        return array_all(is_array($schema['enum'] ?? null) ? $schema['enum'] : [], static fn (mixed $value): bool => ! is_array($value));
    }
}
