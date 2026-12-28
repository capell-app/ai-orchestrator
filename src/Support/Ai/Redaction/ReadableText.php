<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai\Redaction;

/**
 * A text as a person reads it, with the marks of JSON and HTML as the characters they stand for. Otherwise the "n" of
 * a new line is taken for the first letter of an address. Parts are masked in the text as it was written.
 */
final class ReadableText
{
    private const string MARK = '/(\\\\+(?:u[0-9a-fA-F]{4}|["\/bfnrt])?|&(?:[A-Za-z][A-Za-z0-9]{1,30}|#\d{1,7}|#[xX][0-9a-fA-F]{1,6});)/';

    public private(set) string $words = '';

    /** @var list<array{int, int}> Where a piece starts in the words, and in the text as written. */
    private array $pieces = [];

    /** @var array<int, array{int, string}> Start in the words => end in the words, placeholder. */
    private array $masked = [];

    private readonly string $written;

    public function __construct(string $text)
    {
        $this->written = mb_check_encoding($text, 'UTF-8') ? $text : mb_scrub($text, 'UTF-8');
        $offset = 0;

        foreach ((array) preg_split(self::MARK, $this->written, -1, PREG_SPLIT_DELIM_CAPTURE) as $index => $piece) {
            $piece = (string) $piece;
            $this->pieces[] = [strlen($this->words), $offset];
            $this->words .= $index % 2 === 1 ? $this->character($piece) : $piece;
            $offset += strlen($piece);
        }
    }

    /** Hides a part of the words. It is not found again: brackets take its place. */
    public function mask(int $start, int $length, string $placeholder): void
    {
        $this->masked[$start] = [$start + $length, $placeholder];
        $this->words = substr_replace($this->words, str_repeat('[', $length), $start, $length);
    }

    public function masked(): string
    {
        ksort($this->masked);
        $text = '';
        $offset = 0;
        $piece = 0;

        foreach ($this->masked as $start => [$end, $placeholder]) {
            $from = $this->writtenOffset($start, $piece);
            $text .= substr($this->written, $offset, $from - $offset) . $placeholder;
            $offset = $this->writtenOffset($end, $piece);
        }

        return $text . substr($this->written, $offset);
    }

    private function writtenOffset(int $offset, int &$piece): int
    {
        while (isset($this->pieces[$piece + 1]) && $this->pieces[$piece + 1][0] <= $offset) {
            $piece++;
        }

        [$inWords, $asWritten] = $this->pieces[$piece];

        return $asWritten + $offset - $inWords;
    }

    private function character(string $mark): string
    {
        if ($mark[0] === '&') {
            // "&ndash;", "&#64;" and "&uuml;" are a dash, an at sign and a letter to the reader.
            $character = html_entity_decode($mark, ENT_QUOTES | ENT_HTML5, 'UTF-8');

            return mb_strlen($character, 'UTF-8') === 1 ? $character : $mark;
        }

        $code = ltrim($mark, '\\');

        return match (true) {
            $code === '' => '\\',
            $code[0] === 'u' => mb_chr((int) hexdec(substr($code, 1)), 'UTF-8') ?: "\u{FFFD}",
            default => strtr($code, ['b' => "\x08", 'f' => "\f", 'n' => "\n", 'r' => "\r", 't' => "\t"]),
        };
    }
}
