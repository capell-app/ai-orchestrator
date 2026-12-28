<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions\PageQuestions;

use Capell\AIOrchestrator\Actions\Ai\AssertProviderCallAllowedAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Data\PageQuestions\PageQuestionData;
use Capell\AIOrchestrator\Enums\AiGenerationRequestStatus;
use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use Capell\AIOrchestrator\Exceptions\AIOrchestratorPolicyGuardrailException;
use Capell\AIOrchestrator\Exceptions\PageQuestionRefusedException;
use Capell\AIOrchestrator\Jobs\AnswerPageQuestionJob;
use Capell\AIOrchestrator\Models\AiGenerationRequest;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Support\Ai\AiRateLimiter;
use Capell\AIOrchestrator\Support\Ai\PageQuestionPrompt;
use Capell\AIOrchestrator\Support\Ai\PageQuestionRows;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;

/**
 * Queues a question about a page and gives back its number. The caller has checked that the person may see the page.
 *
 * @method static int run(Authenticatable&Model $person, PageQuestionData $data)
 */
final class AskAboutPageAction
{
    use AsFake;
    use AsObject;

    public const int LONGEST_QUESTION = 2_000;

    public const int MOST_EARLIER_QUESTIONS = 10;

    public function __construct(
        private readonly AIOrchestratorRuntimeSettingsData $settings,
        private readonly AiRateLimiter $rateLimiter,
        private readonly PageQuestionPrompt $prompt,
    ) {}

    /** @throws PageQuestionRefusedException when nothing was queued */
    public function handle(Authenticatable&Model $person, PageQuestionData $data): int
    {
        $question = trim($data->question);

        $this->refuseWhen(! AiConnection::connected(), PageQuestionProblem::NotConnected);
        $this->refuseWhen(AiConnection::needsMonthlyLimit(), PageQuestionProblem::NoMonthlyLimit);
        $this->refuseWhen($question === '', PageQuestionProblem::Empty);
        $this->refuseWhen(mb_strlen($question) > self::LONGEST_QUESTION, PageQuestionProblem::QuestionTooLong);
        $this->refuseWhen(count($data->earlier) > self::MOST_EARLIER_QUESTIONS, PageQuestionProblem::ConversationTooLong);
        $this->refuseWhen($this->length($question, $data) > $this->longestPrompt(), PageQuestionProblem::PageTooLong);

        $id = $person->getAuthIdentifier();
        $id = is_int($id) || is_string($id) ? $id : null;

        try {
            AssertProviderCallAllowedAction::run($this->model(), $id);
        } catch (AIOrchestratorPolicyGuardrailException $exception) {
            throw new PageQuestionRefusedException(PageQuestionProblem::LimitReached, $exception->getMessage(), $exception);
        }

        $this->makeRoom($person);

        try {
            $this->rateLimiter->checkLimit((string) $id, 'page_question');
        } catch (RuntimeException $exception) {
            throw new PageQuestionRefusedException(PageQuestionProblem::TooMany, previous: $exception);
        }

        try {
            $request = AiGenerationRequest::query()->create([
                'fingerprint' => PageQuestionRows::fingerprint($person),
                'status' => AiGenerationRequestStatus::Queued,
                'site_id' => $data->siteId,
                'payload' => ['question' => $question, 'page' => $data->page, 'earlier' => $data->earlier, 'person' => $id, 'words' => $data->words],
                // The clean-up runs once a day, so what nobody fetched is gone within a day.
                'expires_at' => now()->addSeconds(PageQuestionRows::GIVE_UP_AFTER_SECONDS),
            ]);
        } catch (UniqueConstraintViolationException $exception) {
            // Asked twice at the same moment, in two windows.
            throw new PageQuestionRefusedException(PageQuestionProblem::AlreadyAsking, previous: $exception);
        }

        $job = new AnswerPageQuestionJob($request->id);
        $connection = config('capell-ai-orchestrator.queue.connection');
        $queue = config('capell-ai-orchestrator.queue.name', 'ai');

        dispatch($job
            ->onConnection(is_string($connection) && $connection !== '' ? $connection : null)
            ->onQueue(is_string($queue) && $queue !== '' ? $queue : null));

        return $request->id;
    }

    /** An answer nobody fetched, or a question nobody is working on any more, gives way to the new one. */
    private function makeRoom(Authenticatable $person): void
    {
        $open = PageQuestionRows::of($person)->first();

        if (! $open instanceof AiGenerationRequest) {
            return;
        }

        $working = in_array($open->status, [AiGenerationRequestStatus::Queued, AiGenerationRequestStatus::Running], true)
            && $open->created_at?->gt(now()->subSeconds(PageQuestionRows::GIVE_UP_AFTER_SECONDS)) === true;

        $this->refuseWhen($working, PageQuestionProblem::AlreadyAsking);

        PageQuestionRows::of($person)->whereKey($open->getKey())->delete();
    }

    private function length(string $question, PageQuestionData $data): int
    {
        return array_sum(array_map(
            static fn (array $message): int => mb_strlen($message['content']),
            $this->prompt->messages($question, $data->page, $data->earlier, $data->words !== []),
        ));
    }

    private function longestPrompt(): int
    {
        $limit = $this->settings->provider['max_prompt_chars'] ?? null;

        return is_numeric($limit) ? max(1, (int) $limit) : 60_000;
    }

    private function model(): string
    {
        $model = $this->settings->provider['model'] ?? null;

        return is_string($model) ? $model : '';
    }

    private function refuseWhen(bool $refused, PageQuestionProblem $problem): void
    {
        throw_if($refused, new PageQuestionRefusedException($problem));
    }
}
