<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai\Redaction;

final readonly class RedactionResultData
{
    /**
     * @param  list<string>  $texts  The redacted texts, in the order they were given.
     * @param  array<string, string>  $replacements  Placeholder => original value.
     */
    public function __construct(
        public array $texts,
        public array $replacements = [],
    ) {}

    public function restore(string $text): string
    {
        if ($this->replacements === []) {
            return $text;
        }

        // A provider sometimes changes the capitals, in a heading for one.
        $originals = array_change_key_case($this->replacements);
        $placeholders = implode('|', array_map(static fn (string $placeholder): string => preg_quote($placeholder, '/'), array_keys($originals)));
        $restored = (string) preg_replace_callback(
            '/' . $placeholders . '/i',
            static fn (array $match): string => $originals[strtolower($match[0])] ?? $match[0],
            $text,
        );

        return $this->restoreRewritten($restored, $originals);
    }

    /**
     * A placeholder the provider wrote in another way must not reach a visitor either. Only a word for the same kind
     * of detail counts: "[Bild 1]" or "[Schritt 1]" in an answer are the provider's own words, and a number put in
     * their place would be a detail where nobody wrote one.
     *
     * @param  array<string, string>  $originals
     */
    private function restoreRewritten(string $text, array $originals): string
    {
        return Placeholder::replace($text, static fn (string $name, int $number, string $written): string => $originals[$name] ?? $written);
    }
}
