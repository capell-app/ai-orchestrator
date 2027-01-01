<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

use Capell\AIOrchestrator\Support\Ai\Redaction\PromptRedactor;
use Capell\AIOrchestrator\Support\Ai\Redaction\RedactionResultData;
use Prism\Prism\ValueObjects\Messages\AssistantMessage;
use Prism\Prism\ValueObjects\Messages\UserMessage;

/**
 * The words of one request to the provider. A request without earlier answers is a single user prompt; a
 * conversation keeps its messages apart and in order, because an answer read as the person's own words misleads.
 */
final readonly class OutboundPrompt
{
    /** @param list<array{role: 'user'|'assistant', content: string}> $conversation Empty unless there is an earlier answer. */
    private function __construct(
        public string $system,
        public string $user,
        public array $conversation = [],
        public ?RedactionResultData $redaction = null,
    ) {}

    public static function fromMessages(mixed $messages): self
    {
        $system = [];
        $conversation = [];

        foreach (is_iterable($messages) ? $messages : [] as $message) {
            if (! is_array($message)) {
                continue;
            }

            $content = is_scalar($message['content'] ?? null) ? (string) $message['content'] : '';
            $role = $message['role'] ?? null;

            if ($role === 'system') {
                $system[] = $content;
            } elseif ($role === 'user' || $role === 'assistant') {
                $conversation[] = ['role' => $role, 'content' => $content];
            }
        }

        $isConversation = in_array('assistant', array_column($conversation, 'role'), true);

        return new self(
            implode("\n\n", $system),
            $isConversation ? '' : implode("\n\n", array_column($conversation, 'content')),
            $isConversation ? $conversation : [],
        );
    }

    /** Everything is masked together, so one value has one placeholder throughout. */
    public function redactedBy(PromptRedactor $redactor): self
    {
        $redaction = $redactor->redact($this->system, $this->user, ...array_column($this->conversation, 'content'));
        $conversation = [];

        foreach ($this->conversation as $index => $message) {
            $conversation[] = ['role' => $message['role'], 'content' => $redaction->texts[$index + 2]];
        }

        return new self($redaction->texts[0], $redaction->texts[1], $conversation, $redaction);
    }

    /** Every word of it, in one text. */
    public function text(): string
    {
        return implode("\n", [$this->system, $this->user, ...array_column($this->conversation, 'content')]);
    }

    /**
     * The system text as it is sent. The request to keep placeholders is added here and not to the prompt itself, so
     * the digest of an authorised request stays the same.
     */
    public function systemToSend(): string
    {
        $placeholders = array_keys($this->redaction->replacements ?? []);

        return $placeholders === [] ? $this->system : ltrim($this->system . "\n\n" . sprintf(
            'Words in brackets such as %s stand for real contact details. Copy each one exactly as it is written, also in a translation. Do not translate, change or invent them.',
            $placeholders[0],
        ));
    }

    public function length(): int
    {
        return mb_strlen($this->system . $this->user . implode('', array_column($this->conversation, 'content')));
    }

    /** Two requests that differ only in masked values must not be taken for the same one. */
    public function redactionDigest(): ?string
    {
        return $this->redaction instanceof RedactionResultData
            ? hash('sha256', json_encode($this->redaction->replacements, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE))
            : null;
    }

    /** The provider's answer with the real details in the place of their placeholders. */
    public function restore(string $answer): string
    {
        return $this->redaction?->restore($answer) ?? $answer;
    }

    /** @return list<UserMessage|AssistantMessage> */
    public function prismMessages(): array
    {
        return array_map(
            static fn (array $message): UserMessage|AssistantMessage => $message['role'] === 'assistant'
                ? new AssistantMessage($message['content'])
                : new UserMessage($message['content']),
            $this->conversation,
        );
    }
}
