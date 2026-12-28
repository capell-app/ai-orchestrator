<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

/**
 * The words of a page as its editor holds them: HTML, the rich editor's document or a list of blocks.
 * Headings, lists and tables keep a mark a model can read. Settings of blocks, comments and scripts are left out.
 */
final class EditorText
{
    private const array LINE_NODES = ['paragraph', 'codeBlock', 'detailsSummary', 'tableRow', 'horizontalRule'];

    /** A name, a setting, an address, a colour, a date or an id: "selected-variant", "h2", "/shop", "2026-12-24". */
    private const string MACHINE_WORD = '~^(?:[a-z0-9_\-.:/\\\\#@?&=%+]*|[A-Za-z][A-Za-z0-9+.\-]*:\S+|[0-9A-Fa-f]{8}-[0-9A-Fa-f\-]{27}|[0-9A-Z]{26}|\d{4}-\d\d-\d\dT\S+|[A-Za-z0-9_]*(?:\\\\[A-Za-z0-9_]+)+)$~D';

    public static function from(mixed $content): string
    {
        if (is_string($content)) {
            $decoded = json_decode($content, true);

            return is_array($decoded) ? self::from($decoded) : self::tidy(self::fromHtml($content));
        }

        return is_array($content) ? self::tidy(self::isDocument($content) ? self::fromNode($content) : self::fromBlocks($content)) : '';
    }

    /**
     * A page made of blocks holds a list, which one piece of text cannot replace.
     */
    public static function isMadeOfBlocks(mixed $content): bool
    {
        return is_array($content) && $content !== [] && ! self::isDocument($content);
    }

    /**
     * @param  array<array-key, mixed>  $content
     */
    private static function isDocument(array $content): bool
    {
        return ($content['type'] ?? null) === 'doc';
    }

    /**
     * @param  array<array-key, mixed>  $node
     */
    private static function fromNode(array $node): string
    {
        $type = is_string($node['type'] ?? null) ? $node['type'] : '';
        $attributes = is_array($node['attrs'] ?? null) ? $node['attrs'] : [];

        if ($type === 'text') {
            return is_string($node['text'] ?? null) ? $node['text'] : '';
        }

        if ($type === 'customBlock') {
            return self::fromBlocks(is_array($attributes['config'] ?? null) ? $attributes['config'] : []) . "\n\n";
        }

        $texts = [];

        foreach (is_array($node['content'] ?? null) ? $node['content'] : [] as $child) {
            if (is_array($child)) {
                $texts[] = self::fromNode($child);
            }
        }

        $text = implode('', $texts);

        return match (true) {
            $type === 'hardBreak' => "\n",
            $type === 'image' => is_string($attributes['alt'] ?? null) ? $attributes['alt'] . "\n" : '',
            $type === 'mention' => is_string($attributes['label'] ?? null) ? $attributes['label'] : '',
            $type === 'heading' => str_repeat('#', is_int($attributes['level'] ?? null) ? min(6, max(1, $attributes['level'])) : 2) . ' ' . $text . "\n\n",
            $type === 'listItem' => '- ' . trim($text) . "\n",
            $type === 'tableCell', $type === 'tableHeader' => '| ' . trim((string) preg_replace('/\s+/u', ' ', $text)) . ' ',
            in_array($type, self::LINE_NODES, true) => $text . "\n" . ($type === 'tableRow' ? '' : "\n"),
            default => $text,
        };
    }

    /**
     * @param  array<array-key, mixed>  $content
     */
    private static function fromBlocks(array $content): string
    {
        if (self::isDocument($content)) {
            return self::fromNode($content);
        }

        if (is_string($content['type'] ?? null)) {
            // What a block is called is not something it says.
            unset($content['type']);
        }

        unset($content['__capell']);
        $texts = [];

        foreach ($content as $value) {
            if (is_array($value)) {
                $texts[] = self::fromBlocks($value);
            } elseif (is_string($value) && preg_match(self::MACHINE_WORD, trim($value)) !== 1) {
                $texts[] = self::fromHtml($value);
            }
        }

        return implode("\n", array_filter($texts, static fn (string $text): bool => trim($text) !== ''));
    }

    private static function fromHtml(string $html): string
    {
        $html = (string) preg_replace('~<!--.*?(?:-->|$)|<(script|style|template)\b.*?(?:</\1\s*>|$)~is', '', mb_convert_encoding($html, 'UTF-8', 'UTF-8'));
        $html = (string) preg_replace_callback('~<h([1-6])\b[^>]*>~i', static fn (array $match): string => "\n" . str_repeat('#', (int) $match[1]) . ' ', $html);
        $html = (string) preg_replace('~<li\b[^>]*>~i', "\n- ", $html);
        $html = (string) preg_replace('~<t[dh]\b[^>]*>~i', '| ', $html);
        $html = (string) preg_replace('~</t[dh]\s*>~i', ' ', $html);
        $html = (string) preg_replace('~</(?:p|h[1-6]|div|section|blockquote|ul|ol|table)\s*>~i', "\n\n", $html);
        $html = (string) preg_replace('~<br\s*/?>|</(?:tr|dt|dd|figcaption)\s*>~i', "\n", $html);

        return html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private static function tidy(string $text): string
    {
        $text = (string) preg_replace('/[^\S\n]+/u', ' ', mb_convert_encoding($text, 'UTF-8', 'UTF-8'));

        return trim((string) preg_replace(['/ *\n */', '/\n{3,}/'], ["\n", "\n\n"], $text));
    }
}
