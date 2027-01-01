<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Data\PageQuestions;

use Capell\AIOrchestrator\Enums\PageQuestionProblem;

/**
 * Where a question stands: still waiting, answered, or without an answer.
 *
 * @phpstan-type WordChange array{mark: string, old: string, text: string}
 */
final readonly class PageAnswerData
{
    /**
     * @param  list<array{label: string, text: string}>  $suggestions
     * @param  list<WordChange>  $changes
     * @param  int  $leftOut  how many changes could not be used
     * @param  list<string>  $searches  what to look up in the admin; Capell does that, as the person who asked
     */
    private function __construct(
        public bool $waiting,
        public string $answer = '',
        public array $suggestions = [],
        public ?PageQuestionProblem $problem = null,
        public ?string $explanation = null,
        public array $changes = [],
        public int $leftOut = 0,
        public array $searches = [],
    ) {}

    public static function waiting(): self
    {
        return new self(waiting: true);
    }

    /**
     * @param  list<array{label: string, text: string}>  $suggestions
     * @param  list<WordChange>  $changes
     * @param  list<string>  $searches
     */
    public static function answered(string $answer, array $suggestions, array $changes = [], int $leftOut = 0, array $searches = []): self
    {
        return new self(waiting: false, answer: $answer, suggestions: $suggestions, changes: $changes, leftOut: $leftOut, searches: $searches);
    }

    public static function without(PageQuestionProblem $problem, ?string $explanation = null): self
    {
        return new self(waiting: false, problem: $problem, explanation: $explanation);
    }

    /** @param array<array-key, mixed>|null $stored */
    public static function fromStored(?array $stored): self
    {
        $answer = $stored['answer'] ?? null;

        if (! is_string($answer) || trim($answer) === '') {
            return self::without(PageQuestionProblem::NoAnswer);
        }

        $suggestions = [];

        foreach (is_array($stored['suggestions'] ?? null) ? $stored['suggestions'] : [] as $suggestion) {
            $label = is_array($suggestion) ? ($suggestion['label'] ?? null) : null;
            $text = is_array($suggestion) ? ($suggestion['text'] ?? null) : null;

            if (is_string($label) && is_string($text) && trim($text) !== '') {
                $suggestions[] = ['label' => trim($label), 'text' => trim($text)];
            }
        }

        $changes = [];

        foreach (is_array($stored['changes'] ?? null) ? $stored['changes'] : [] as $change) {
            if (is_array($change) && is_string($change['mark'] ?? null) && is_string($change['old'] ?? null) && is_string($change['text'] ?? null)) {
                $changes[] = ['mark' => $change['mark'], 'old' => $change['old'], 'text' => $change['text']];
            }
        }

        $searches = is_array($stored['searches'] ?? null) ? array_values(array_filter($stored['searches'], is_string(...))) : [];

        return self::answered(trim($answer), $suggestions, $changes, is_int($stored['leftOut'] ?? null) ? $stored['leftOut'] : 0, $searches);
    }

    /** @return array<string, mixed> what {@see self::fromStored()} reads */
    public function toStore(): array
    {
        return ['answer' => $this->answer, 'suggestions' => $this->suggestions, 'changes' => $this->changes, 'leftOut' => $this->leftOut, 'searches' => $this->searches];
    }
}
