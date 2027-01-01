<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Data\PageQuestions;

/**
 * One question about a page, with the words of the page and what was said before. `words` are the ones the answer may
 * give new words for, by the mark they have in the page. Whoever asks decides which, and shows them to the person first.
 * With `finds` the question is about the admin: `page` then holds the names of the screens and pages the person may open,
 * and the answer can say what to look up.
 */
final readonly class PageQuestionData
{
    /**
     * @param  list<array{question: string, answer: string}>  $earlier
     * @param  array<string, string>  $words
     */
    public function __construct(
        public string $question,
        public string $page,
        public array $earlier = [],
        public ?int $siteId = null,
        public array $words = [],
        public bool $finds = false,
    ) {}
}
