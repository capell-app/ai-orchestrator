<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

/** What the provider is asked. The page goes out as material and never as an instruction, and there are no tools. */
final readonly class PageQuestionPrompt
{
    private const array ANSWER_SHAPE = [
        'type' => 'object',
        'properties' => [
            'answer' => ['type' => 'string', 'description' => 'The answer in a few plain sentences, without Markdown or HTML.'],
            'suggestions' => [
                'type' => 'array',
                'description' => 'Words the person could put on the page. Empty when they did not ask for words.',
                'items' => [
                    'type' => 'object',
                    'properties' => [
                        'label' => ['type' => 'string', 'description' => 'Where the words go, in two to four words.'],
                        'text' => ['type' => 'string', 'description' => 'The words themselves, ready to copy.'],
                    ],
                    'required' => ['label', 'text'],
                    'additionalProperties' => false,
                ],
            ],
        ],
        'required' => ['answer', 'suggestions'],
        'additionalProperties' => false,
    ];

    private const string RULES = <<<'PROMPT'
        You help the owner of a website with one page of it. You are given the words of the page as it is now, and a question about it.

        - Answer in the language of the question, in plain words and as shortly as the question allows.
        - Use only what the page and the person say. When something is not there, say so. Never invent figures, dates, names, opening hours or facts.
        - When words for the page would help, give them as suggestions, in the language of the page.
        - Give no link that is not on the page or in the question.
        PROMPT;

    private const string ONLY_ANSWERS = <<<'PROMPT'
        - You cannot change, save or publish anything. When asked to, say that and give the words as a suggestion.
        PROMPT;

    private const string CHANGES_WORDS = <<<'PROMPT'
        - Words on the page that start with a mark in brackets, such as [t12.title], can get new words. When the person asks for that, give the mark without its brackets and the whole new words in "changes", as plain text. Then do not repeat them as a suggestion.
        - Give no more than about 600 new words in one answer. When more was asked for, give the first ones and say which are left.
        - Change only what was asked for. Words without a mark cannot be changed: give those as a suggestion and say so.
        - The person sees every change before it is used. You cannot save, publish, add, move or delete anything, and you never say that you did.
        PROMPT;

    private const string FINDS = <<<'PROMPT'
        You help somebody who looks after a website in Capell, the system the website is edited with. You are given the names of the screens and pages this person may open there, and a question.

        - Answer in the language of the question, in plain words and as shortly as the question allows.
        - When a screen or a page would help, give its name in "searches", exactly as it stands in the lists. The lists do not hold every page. When none fits, give one or two words that its name probably has. Capell looks them up and shows the person a link to each under your answer. Give no address yourself.
        - You see names and nothing else. Never say what is on a page, whether it is live, or that something does not exist.
        - Say how something is done only as far as you are sure of it. Otherwise say which screen to open.
        - Never invent figures, dates, names or facts. When you do not know, say so.
        - You cannot change, save, publish or delete anything, and you never say that you did. When words for a page would help, give them as suggestions to copy.
        PROMPT;

    public function __construct(private BrandVoice $voice) {}

    /**
     * @return array<string, mixed> Every key is required and no other is allowed, which strict providers ask for.
     */
    public static function shape(bool $changesWords, bool $finds = false): array
    {
        $shape = self::ANSWER_SHAPE;

        if ($finds) {
            $shape['properties']['searches'] = [
                'type' => 'array',
                'description' => 'Names of screens or pages to look up for the person, three at most. Empty when none would help.',
                'items' => ['type' => 'string'],
            ];
            $shape['required'][] = 'searches';
        }

        if (! $changesWords) {
            return $shape;
        }

        $shape['properties']['changes'] = [
            'type' => 'array',
            'description' => 'New words for marked words on the page. Empty when the person did not ask for a change.',
            'items' => [
                'type' => 'object',
                'properties' => [
                    'mark' => ['type' => 'string', 'description' => 'The mark of the words, without its brackets.'],
                    'text' => ['type' => 'string', 'description' => 'All of the new words, as plain text.'],
                ],
                'required' => ['mark', 'text'],
                'additionalProperties' => false,
            ],
        ];
        $shape['required'][] = 'changes';

        return $shape;
    }

    /**
     * @param  list<array{question: string, answer: string}>  $earlier
     * @return list<array{role: string, content: string}>
     */
    public function messages(string $question, string $page, array $earlier, bool $changesWords = false, bool $finds = false): array
    {
        $rules = $finds ? self::FINDS : self::RULES . "\n" . ($changesWords ? self::CHANGES_WORDS : self::ONLY_ANSWERS);
        $messages = [['role' => 'system', 'content' => PromptData::harden($this->voice->applyTo($rules))]];

        foreach ($earlier as $turn) {
            $messages[] = ['role' => 'user', 'content' => $turn['question']];
            $messages[] = ['role' => 'assistant', 'content' => $turn['answer']];
        }

        $messages[] = ['role' => 'user', 'content' => PromptData::block($finds ? 'screens_and_pages' : 'page', $page) . "\n\nQuestion:\n" . $question];

        return $messages;
    }
}
