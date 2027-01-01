<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

use Illuminate\Support\Str;

/** What an AI service said about a failure, fit for the server log: without a key, and without what was asked. */
final class ServiceWords
{
    /** The shortest piece of the prompt that is taken out, in characters. Shorter ones are ordinary words. */
    private const int PIECE = 12;

    private const int LONGEST = 300;

    /** @param  list<string>  $keys */
    public static function forLog(string $words, string $asked, array $keys = []): string
    {
        $words = str_replace(array_filter($keys, static fn (string $key): bool => $key !== ''), '[key]', $words);
        // The services repeat a refused key in part, such as "sk-proj-****abcd".
        $words = (string) preg_replace('/\b(?:sk|rk|pk|AIza|Bearer)[-_ ]?[\w*.\-]{4,}/u', '[key]', $words);
        $words = Str::limit(Str::squish($words), self::LONGEST);

        return self::without($words, Str::squish($asked));
    }

    private static function without(string $words, string $asked): string
    {
        $kept = '';
        $length = mb_strlen($words);

        for ($start = 0; $start < $length;) {
            $size = self::PIECE;

            if ($start + $size > $length || ! str_contains($asked, mb_substr($words, $start, $size))) {
                $kept .= mb_substr($words, $start, 1);
                $start++;

                continue;
            }

            while ($start + $size < $length && str_contains($asked, mb_substr($words, $start, $size + 1))) {
                $size++;
            }

            $kept .= '[…]';
            $start += $size;
        }

        return $kept;
    }
}
