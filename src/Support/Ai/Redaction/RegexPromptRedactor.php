<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai\Redaction;

use Override;

final class RegexPromptRedactor implements PromptRedactor
{
    /** Any script that puts spaces between words. In the others, the words before an address would be taken with it. */
    private const string LETTER = '[\p{Latin}\p{Greek}\p{Cyrillic}\p{Arabic}\p{Hebrew}\p{Devanagari}\p{M}]';

    private const string EMAIL = '/(?:' . self::LETTER . '|[\p{Nd}._%+\-])+@(?:' . self::LETTER . '|[\p{Nd}.\-])+\.' . self::LETTER . '{2,}/u';

    /** Every space people and programs put inside a number: plain, non-breaking, thin, as wide as a digit. */
    private const string SPACES = ' \x{A0}\x{2000}-\x{200A}\x{202F}\x{205F}\x{3000}';

    private const string SPACE = '[' . self::SPACES . ']';

    private const string SEPARATOR = '[' . self::SPACES . '\-\x{2010}\x{2011}.()]';

    /**
     * The long dashes and the minus sign. Like a slash and " - " they also stand between amounts and hours, so only a
     * run that begins like a phone number may hold them.
     */
    private const string WIDE_DASH = '\x{2012}-\x{2015}\x{2212}';

    private const string JOINT = '(?:[\/' . self::WIDE_DASH . ']|' . self::SEPARATOR . ')';

    private const string LINE_BREAK = '(?:\r\n?|\n)';

    /** Not inside a word or a figure such as "1.299", but straight after "Tel." */
    private const string NUMBER_BEGINS = '(?<![A-Za-z0-9_])(?<!\d\.)';

    private const string NUMBER_ENDS = '(?![A-Za-z0-9_])';

    private const string BETWEEN_GROUPS = self::SPACE . '?[\-\x{2010}\x{2011}' . self::WIDE_DASH . '\/]' . self::SPACE . '?';

    /** What only a phone number begins with. A slash and " - " also stand between amounts, so they need one of these. */
    private const string PHONE_BEGINS = '(?=\+|\(?0(?:\d|' . self::SPACE . '?\()|\(\d{2,5}\)'
        . '|\d{3}' . self::BETWEEN_GROUPS . '\d{3}(?:' . self::BETWEEN_GROUPS . ')?' . self::LINE_BREAK . '?\d{4}(?!\d))';

    private const string PHONE = '/' . self::NUMBER_BEGINS . '(?:'
        . self::PHONE_BEGINS . '\+?\(?\d(?:' . self::JOINT . '{0,3}\d){8,59}' . self::NUMBER_ENDS
        . '|\+?\(?\d(?:' . self::SEPARATOR . '{0,2}\d){8,59}' . self::NUMBER_ENDS . ')/u';

    /** A phone number that goes on in the next line. Numbers that are whole in their own line are masked before. */
    private const string BROKEN_PHONE = '/' . self::NUMBER_BEGINS . self::PHONE_BEGINS
        . '(\+?\(?\d(?:' . self::JOINT . '{0,3}\d)*)' . self::JOINT . '{0,2}' . self::LINE_BREAK . '[ \t]*'
        . '(\(?\d(?:' . self::JOINT . '{0,3}\d)*)' . self::NUMBER_ENDS . '/u';

    /** Where a number can start inside a run of digits: a group that starts with a zero. */
    private const string NUMBER_START = '/(?<=[' . self::SPACES . '.\-\/\x{2010}\x{2011}' . self::WIDE_DASH . '])\(?0\d/u';

    private const string DASH = self::SPACE . '?[\-\x{2010}\x{2011}' . self::WIDE_DASH . ']' . self::SPACE . '?';

    private const string TIME = '(?:[01]?\d|2[0-4])(?:\.[0-5]\d)?';

    private const string HOURS_OR_YEARS = self::TIME . self::DASH . self::TIME . '|24\/7|(?:19|20)\d{2}(?:[\-\/](?:19|20)?\d{2})?';

    private const string DAY = '(?:(?:19|20)\d{2}(?:-\d{1,2}-|\/\d{1,2}\/|\.\d{1,2}\.)\d{1,2}'
        . '|(?:0?[1-9]|[12]\d|3[01])(?:-\d{1,2}-|\/\d{1,2}\/|\.\d{1,2}\.)(?:19|20)\d{2})';

    /** Dates, and ranges of them, are written with the same signs as a phone number. */
    private const string DATES = '/(?<![\d+])(?<!\d[.\/\-])' . self::DAY . '(?:' . self::DASH . self::DAY . ')*(?!\d)/u';

    /** Nothing but opening hours, such as "08.00 - 12.00 / 13.00 - 17.00". */
    private const string ONLY_HOURS = '/^\d{1,2}\.[0-5]\d(?:[^\d.]+\d{1,2}\.[0-5]\d)+$/u';

    #[Override]
    public function redact(string ...$texts): RedactionResultData
    {
        /** @var array<string, string> $placeholders original => placeholder */
        $placeholders = [];
        $taken = array_merge([], ...array_map(Placeholder::namesIn(...), array_values($texts)));
        $counts = ['email' => 0, 'phone' => 0];

        $mask = function (string $kind, string $value) use (&$placeholders, &$counts, $taken): string {
            $key = $kind . ':' . mb_strtolower($value);

            if (! isset($placeholders[$key])) {
                // A text that already holds such words keeps them: they do not stand for this value.
                do {
                    $counts[$kind]++;
                    $placeholder = Placeholder::name($kind, $counts[$kind]);
                } while (in_array($placeholder, $taken, true));

                $placeholders[$key] = $placeholder;
            }

            return $placeholders[$key];
        };

        $redacted = [];
        $replacements = [];

        foreach ($texts as $text) {
            $readable = new ReadableText($text);
            $hide = function (string $kind, int $offset, string $value) use ($mask, $readable, &$replacements): void {
                // The answer may be JSON, where a line break inside a value is not allowed.
                $shown = (string) preg_replace('/' . self::SPACE . '*' . self::LINE_BREAK . '[ \t]*/u', ' ', $value);
                $placeholder = $mask($kind, $shown);
                $replacements[$placeholder] ??= $shown;
                $readable->mask($offset, strlen($value), $placeholder);
            };

            preg_match_all(self::EMAIL, $readable->words, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$address, $offset]) {
                $hide('email', $offset, $address);
            }

            $words = $readable->words;
            preg_match_all(self::PHONE, $words, $matches, PREG_OFFSET_CAPTURE);

            foreach ($matches[0] as [$run, $offset]) {
                foreach ($this->numbersIn($run, substr($words, 0, $offset), substr($words, $offset + strlen($run))) as $part) {
                    $number = (string) preg_replace('/[' . self::SPACES . '\-\x{2010}\x{2011}' . self::WIDE_DASH . '.(\/]+$/u', '', $part);

                    // Only number-like runs with enough digits are phone numbers; dates and short numbers stay.
                    if ($this->digits($number) >= 9 && ! $this->isYearList($number) && preg_match(self::ONLY_HOURS, $number) !== 1) {
                        $hide('phone', $offset, $number);
                    }

                    $offset += strlen($part);
                }
            }

            preg_match_all(self::BROKEN_PHONE, $readable->words, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

            foreach ($matches as [[$number, $offset], [$firstLine], [$secondLine]]) {
                if ($this->isOneNumber($firstLine, $secondLine)) {
                    $hide('phone', $offset, $number);
                }
            }

            $redacted[] = $readable->masked();
        }

        return new RedactionResultData($redacted, $replacements);
    }

    /** Two lines of figures can also be dates, opening hours, or two codes of the same length. */
    private function isOneNumber(string $firstLine, string $secondLine): bool
    {
        $isListOfCodes = strlen($firstLine) === strlen($secondLine) && ctype_digit($firstLine . $secondLine);
        $isPhone = array_all([$firstLine, $secondLine], static fn (string $line): bool => preg_match(self::DATES, $line) !== 1
            && preg_match('/^(?:' . self::HOURS_OR_YEARS . ')$/u', $line) !== 1);

        return $isPhone && ! $isListOfCodes
            && $this->isWholeNumber($firstLine . $secondLine)
            && $this->digits($firstLine . $secondLine) <= 15;
    }

    /**
     * A run of digits can hold opening hours, a year or a second number beside a phone number. They are taken apart,
     * so that the detail put back in an answer is the phone number and nothing else.
     *
     * @return list<string>
     */
    private function numbersIn(string $run, string $textBefore, string $textAfter): array
    {
        if (preg_match(self::DATES, $run, $match, PREG_OFFSET_CAPTURE) === 1) {
            [$dates, $offset] = $match[0];
            $before = substr($run, 0, $offset);
            $after = substr($run, $offset + strlen($dates));

            return [
                ...($before === '' ? [] : $this->numbersIn($before, $textBefore, $dates . $after . $textAfter)),
                // Kept apart, digit by digit, so that nothing takes it for a number.
                ...mb_str_split($dates),
                ...($after === '' ? [] : $this->numbersIn($after, $textBefore . $before . $dates, $textAfter)),
            ];
        }

        preg_match_all(self::NUMBER_START, $run, $matches, PREG_OFFSET_CAPTURE);
        $parts = [];
        $start = 0;

        foreach ($matches[0] as [, $offset]) {
            $before = substr($run, $start, $offset - $start);
            $isWholeNumber = $this->digits($before) >= 9;
            $isBesideNumber = $this->digits($before) <= 4 && preg_match('/^\(?[0+]/', $before) !== 1;

            if ($this->digits(substr($run, $offset)) >= 9 && ($isWholeNumber || $isBesideNumber)) {
                $parts[] = $before;
                $start = $offset;
            }
        }

        $parts[] = substr($run, $start);
        $last = count($parts) - 1;
        $split = [];

        foreach ($parts as $index => $part) {
            array_push($split, ...$this->withoutHoursAndYears(
                $part,
                $index === 0 ? $textBefore : '',
                $index === $last ? $textAfter : '',
            ));
        }

        return $split;
    }

    /**
     * Takes opening hours or a year off both ends of a phone number, as long as a whole number is left. The hours can
     * begin before the run or end after it, because "24/7", "9:00" and a long dash break a run of digits.
     *
     * @return list<string>
     */
    private function withoutHoursAndYears(string $part, string $textBefore, string $textAfter): array
    {
        if ($this->isYearList($part)) {
            return [$part];
        }

        $endOfHours = preg_match('/\d(?:' . self::DASH . '|:)$/u', $textBefore) === 1 ? '|[0-5]?\d(?:\.[0-5]\d)?' : '';
        $startOfHours = preg_match('/^(?:\/7(?!\d)|:\d{2}|' . self::DASH . '\d)/u', $textAfter) === 1 ? '|' . self::TIME : '';
        $before = '';
        $after = '';

        if (preg_match('/^(?:' . self::HOURS_OR_YEARS . $endOfHours . ')' . self::SPACE . '/u', $part, $match) === 1
            && $this->isWholeNumber(substr($part, strlen($match[0])))) {
            $before = $match[0];
            $part = substr($part, strlen($before));
        }

        if (preg_match('/' . self::SPACE . '\(?(?:' . self::HOURS_OR_YEARS . $startOfHours . ')(?:\/|' . self::SEPARATOR . ')*$/u', $part, $match) === 1
            && $this->isWholeNumber(substr($part, 0, -strlen($match[0])))) {
            $after = $match[0];
            $part = substr($part, 0, -strlen($after));
        }

        return array_values(array_filter([$before, $part, $after], static fn (string $piece): bool => $piece !== ''));
    }

    /** A number that starts with "+" or "00" also holds a country code, so it needs more digits. */
    private function isWholeNumber(string $number): bool
    {
        return $this->digits($number) >= match (true) {
            str_starts_with($number, '+') => 10,
            preg_match('/^\(?00/', $number) === 1 => 12,
            default => 9,
        };
    }

    private function digits(string $text): int
    {
        return mb_strlen((string) preg_replace('/\D/u', '', $text));
    }

    /** A run made only of four-digit years, such as "2023 2024 2025", is not a phone number. */
    private function isYearList(string $run): bool
    {
        $groups = preg_split('/\D+/u', $run, -1, PREG_SPLIT_NO_EMPTY);

        return $groups !== false && $groups !== []
            && array_all($groups, static fn (string $group): bool => preg_match('/^(19|20)\d{2}$/', $group) === 1);
    }
}
