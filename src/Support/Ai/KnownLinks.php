<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

/**
 * Takes links out of an answer that nobody gave the provider. Text on a page can ask for a link to be added, and a
 * provider that follows it must not get that link in front of the owner.
 */
final class KnownLinks
{
    private const string EMAIL = '(?<![\p{L}\p{N}._%+\-])[\p{L}\p{N}._%+\-]+@(?:[\p{L}\p{N}\-]+\.)+\p{L}{2,}';

    /** A domain alone, in small letters and with a common ending. "Booking.com" is a name. */
    private const string DOMAIN = '(?-i:\b(?:[a-z0-9\-]+\.)+(?:com|net|org|info|biz|shop|store|online|site|xyz|app|io|eu|de|at|ch|uk)\b)';

    /** With a scheme or "www.", a domain with a path, an email address or a domain. "Node.js" and "9.30" are words. */
    private const string LINK = '~(?:\b[a-z][a-z0-9+.\-]{1,20}://|\bwww\.|\b(?:mailto|tel|javascript|data):(?=\S)|\b(?:[\p{L}\p{N}\-]+\.)+\p{L}{2,}/)[^\s<>"\'“”„()\[\]{}]*|' . self::EMAIL . '|' . self::DOMAIN . '~iu';

    public static function only(string $answer, string ...$sources): string
    {
        $known = [];

        foreach ($sources as $source) {
            preg_match_all(self::LINK, $source, $links);

            foreach ($links[0] as $link) {
                $address = self::plain($link);
                // Whoever names a page of a site has named the site.
                $known = [...$known, $address, explode('/', $address, 2)[0]];
            }
        }

        $kept = static fn (string $link): bool => in_array(self::plain($link), $known, true);

        // The name of a Markdown link stays when its address goes.
        $answer = (string) preg_replace_callback(
            '~\[([^\]\n]*)\]\(\s*([^)\s]+)[^)\n]*\)~u',
            static fn (array $link): string => $kept($link[2]) ? $link[0] : $link[1],
            $answer,
        );
        $removed = false;
        $answer = (string) preg_replace_callback(self::LINK, static function (array $link) use ($kept, &$removed): string {
            if ($kept($link[0])) {
                return $link[0];
            }

            $removed = true;

            // The full stop after a link belongs to the sentence.
            return preg_match('~[.,;:!?]+$~', $link[0], $end) === 1 ? $end[0] : '';
        }, $answer);

        return $removed ? trim((string) preg_replace(['~[ \t]{2,}~', '~[ \t]+([.,;:!?])~', '~\(\s*\)~'], [' ', '$1', ''], $answer)) : $answer;
    }

    /** "https://www.example.org/" and "example.org" are the same address. */
    private static function plain(string $link): string
    {
        return (string) preg_replace('~^(?:https?://|mailto:)?(?:www\.)?~', '', mb_strtolower(rtrim($link, '.,;:!?/')));
    }
}
