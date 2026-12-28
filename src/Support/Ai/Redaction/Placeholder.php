<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai\Redaction;

/**
 * Finds "[phone-1]" in a text, also when a provider wrote it as "[phone 1]" or translated it to "[Telefon-1]".
 */
final class Placeholder
{
    private const string PATTERN = '/\[\s*((?:[\p{L}\p{M}. \-]|\\\\+u[0-9a-fA-F]{4}){1,40}?)(?:[\s\p{Pd}_]|\\\\+u(?:00[aA]0|20[01][0-9a-fA-F]))*(\d{1,4})\s*\]/u';

    private const array WORDS = [
        'email' => '/mail|correo|courriel|^e-?post$|sähköposti|почт|邮|郵|メール|메일|بريد/iu',
        'phone' => '/phone|fon|foon|puhelin|rufnummer|^t[eé]l\.?$|телеф|τηλ|電話|电话|전화|هاتف/iu',
    ];

    public static function name(string $kind, int $number): string
    {
        return '[' . $kind . '-' . $number . ']';
    }

    /**
     * @return list<string> The names of the placeholders in a text; a form with another word keeps that word.
     */
    public static function namesIn(string $text): array
    {
        $names = [];
        self::replace($text, function (string $name, int $number, string $written) use (&$names): string {
            $names[] = $name;

            return $written;
        });

        return $names;
    }

    /** @param callable(string $name, int $number, string $written): string $replacement */
    public static function replace(string $text, callable $replacement): string
    {
        return preg_replace_callback(self::PATTERN, static function (array $match) use ($replacement): string {
            $word = mb_strtolower($match[1]);
            $kind = array_find_key(self::WORDS, static fn (string $pattern): bool => preg_match($pattern, $word) === 1) ?? $word;

            return $replacement(self::name($kind, (int) $match[2]), (int) $match[2], $match[0]);
        }, $text) ?? $text;
    }
}
