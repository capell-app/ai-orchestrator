<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions\PageQuestions;

use Capell\AIOrchestrator\Actions\Ai\RecordAiGenerationAction;
use Capell\AIOrchestrator\Data\PageQuestions\PageAnswerData;
use Capell\AIOrchestrator\Data\PageQuestions\PageQuestionData;
use Capell\AIOrchestrator\Enums\AiServiceProblem;
use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use Capell\AIOrchestrator\Exceptions\AIOrchestratorPolicyGuardrailException;
use Capell\AIOrchestrator\Exceptions\AiPromptTooLongException;
use Capell\AIOrchestrator\Exceptions\AiServiceRefusedException;
use Capell\AIOrchestrator\Exceptions\PageQuestionRefusedException;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\KnownLinks;
use Capell\AIOrchestrator\Support\Ai\PageQuestionPrompt;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\Ai\Redaction\Placeholder;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Asks the provider once, from a worker. A call that timed out may have been charged, so it is never tried again
 * without the person.
 *
 * @method static PageAnswerData run(PageQuestionData $data, int|string|null $personId, string $askId)
 */
final readonly class AnswerPageQuestionAction
{
    use AsFake;
    use AsObject;

    private const int LONGEST_ANSWER_TOKENS = 2_000;

    private const int MOST_SUGGESTIONS = 5;

    private const int MOST_SEARCHES = 3;

    private const int LONGEST_SEARCH = 80;

    public function __construct(private PrismProvider $provider, private PageQuestionPrompt $prompt) {}

    /** @throws PageQuestionRefusedException when there is no answer to show */
    public function handle(PageQuestionData $data, int|string|null $personId, string $askId): PageAnswerData
    {
        throw_unless(AiConnection::connected(), new PageQuestionRefusedException(PageQuestionProblem::NotConnected));
        throw_if(AiConnection::needsMonthlyLimit(), new PageQuestionRefusedException(PageQuestionProblem::NoMonthlyLimit));

        try {
            $response = $this->provider->chat([
                'messages' => $this->prompt->messages($data->question, $data->page, $data->earlier, $data->words !== [], $data->finds),
                'max_tokens' => self::LONGEST_ANSWER_TOKENS,
                'temperature' => 0.4,
                'site_id' => $data->siteId,
                'user_id' => $personId,
                'ask_id' => $askId,
                'response_schema' => PageQuestionPrompt::shape($data->words !== [], $data->finds),
                'max_attempts' => 1,
                'keep_answer' => false,
            ]);
        } catch (AIOrchestratorPolicyGuardrailException $exception) {
            throw new PageQuestionRefusedException(PageQuestionProblem::LimitReached, $exception->getMessage(), $exception);
        } catch (AiPromptTooLongException $exception) {
            throw new PageQuestionRefusedException(PageQuestionProblem::PageTooLong, previous: $exception);
        } catch (AiServiceRefusedException $exception) {
            throw match ($exception->problem) {
                AiServiceProblem::KeyRefused => new PageQuestionRefusedException(PageQuestionProblem::KeyRefused, previous: $exception),
                AiServiceProblem::Other => new PageQuestionRefusedException(PageQuestionProblem::NoAnswer, previous: $exception),
                default => new PageQuestionRefusedException(PageQuestionProblem::ServiceRefused, $exception->getMessage(), $exception),
            };
        } catch (Throwable $exception) {
            throw new PageQuestionRefusedException(PageQuestionProblem::NoAnswer, previous: $exception);
        }

        $this->record($response, $data->siteId, $personId);

        $stored = json_decode($response->content, true);
        $stored = is_array($stored) ? $stored : [];
        // An answer that asks for anything else, such as publishing, is no answer.
        $isInShape = array_diff_key($stored, ['answer' => true, 'suggestions' => true, ...$data->words === [] ? [] : ['changes' => true], ...$data->finds ? ['searches' => true] : []]) === [];
        $proposed = $stored['changes'] ?? null;
        $answer = PageAnswerData::fromStored($isInShape ? array_diff_key($stored, ['changes' => true]) : null);

        throw_if($answer->problem instanceof PageQuestionProblem, new PageQuestionRefusedException(PageQuestionProblem::NoAnswer));

        // The name of a page can hold a link that somebody wants in front of the owner. The places have links of their own.
        $sources = [$data->question, ...$data->finds ? [] : [$data->page], ...array_column($data->earlier, 'question')];
        $proposed = is_array($proposed) ? $proposed : [];
        $changes = $this->usable($proposed, $data->words, $sources);

        return PageAnswerData::answered(
            KnownLinks::only($answer->answer, ...$sources),
            array_map(static fn (array $suggestion): array => [
                'label' => KnownLinks::only($suggestion['label'], ...$sources),
                'text' => KnownLinks::only($suggestion['text'], ...$sources),
            ], array_slice($answer->suggestions, 0, self::MOST_SUGGESTIONS)),
            $changes,
            count($proposed) - count($changes),
            $data->finds ? $this->searchable($answer->searches) : [],
        );
    }

    /**
     * @param  list<string>  $searches
     * @return list<string>
     */
    private function searchable(array $searches): array
    {
        $words = array_map(static fn (string $search): string => mb_substr(Str::squish(strip_tags($search)), 0, self::LONGEST_SEARCH), $searches);

        return array_slice(array_values(array_unique(array_filter($words, static fn (string $search): bool => $search !== ''))), 0, self::MOST_SEARCHES);
    }

    /**
     * New words for words that were sent with a mark. Anything else is left out: other words, the same words again,
     * HTML, nothing at all, and a stand-in for a contact detail that nobody gave.
     *
     * @param  array<array-key, mixed>  $proposed
     * @param  array<string, string>  $words
     * @param  list<string>  $sources
     * @return list<array{mark: string, old: string, text: string}>
     */
    private function usable(array $proposed, array $words, array $sources): array
    {
        $changes = [];

        foreach ($proposed as $change) {
            $mark = is_array($change) && array_diff_key($change, ['mark' => true, 'text' => true]) === [] ? ($change['mark'] ?? null) : null;
            $mark = is_string($mark) ? trim($mark, '[] ') : '';
            $text = is_array($change) && is_string($change['text'] ?? null) ? trim(KnownLinks::only($change['text'], ...$sources)) : '';
            $isUsable = isset($words[$mark])
                && ! isset($changes[$mark])
                && $text !== ''
                && $text !== $words[$mark]
                && strip_tags($text) === $text
                && array_diff(Placeholder::namesIn($text), Placeholder::namesIn(implode("\n", $sources))) === [];

            if ($isUsable) {
                $changes[$mark] = ['mark' => $mark, 'old' => $words[$mark], 'text' => $text];
            }
        }

        return array_values($changes);
    }

    /** What was used, for the spend limits. The words of the question and the answer are not kept. */
    private function record(AiResponse $response, ?int $siteId, int|string|null $personId): void
    {
        rescue(static fn (): AIGenerationHistory => RecordAiGenerationAction::run([
            'action' => 'page_question',
            'model' => $response->model,
            'site_id' => $siteId,
            'created_by_user_id' => is_numeric($personId) ? (int) $personId : null,
            'prompt_tokens' => $response->metadata['prompt_tokens'] ?? 0,
            'completion_tokens' => $response->metadata['completion_tokens'] ?? 0,
            'total_tokens' => $response->tokensUsed,
            'duration' => $response->duration,
        ]));
    }
}
