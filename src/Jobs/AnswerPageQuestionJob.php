<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Jobs;

use Capell\AIOrchestrator\Actions\PageQuestions\AnswerPageQuestionAction;
use Capell\AIOrchestrator\Data\PageQuestions\PageQuestionData;
use Capell\AIOrchestrator\Enums\AiGenerationRequestStatus;
use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use Capell\AIOrchestrator\Exceptions\PageQuestionRefusedException;
use Capell\AIOrchestrator\Models\AiGenerationRequest;
use Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider;
use Capell\AIOrchestrator\Support\Ai\PageQuestionRows;
use Capell\Core\Actions\Extensions\RunUnderPackageAdmissionAction;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Throwable;

/**
 * @queue-contract-exempt QUEUE001 A call that did not come back may have been charged. The person is told, and asks again.
 */
final class AnswerPageQuestionJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 90;

    public function __construct(public readonly int $requestId) {}

    public function handle(): void
    {
        $request = null;

        // Only the claim is made under the lock. A person who presses Stop would otherwise wait for the provider too.
        RunUnderPackageAdmissionAction::run(AIOrchestratorServiceProvider::$packageName, function () use (&$request): void {
            $request = $this->claim();
        });

        if ($request instanceof AiGenerationRequest) {
            $this->answer($request);
        }
    }

    /** Called when the worker was stopped, so the person is not left waiting. */
    public function failed(?Throwable $exception): void
    {
        $this->finish(AiGenerationRequestStatus::Failed, ['failures' => ['problem' => PageQuestionProblem::NoAnswer->value]]);
    }

    /**
     * A question that was stopped is gone, and one that somebody works on already is not asked twice. One that waited too
     * long for a worker is not asked at all: nobody waits for the answer, and the service would still charge for it.
     */
    private function claim(): ?AiGenerationRequest
    {
        $claimed = AiGenerationRequest::query()
            ->whereKey($this->requestId)
            ->where('status', AiGenerationRequestStatus::Queued)
            ->where('created_at', '>', now()->subSeconds(PageQuestionRows::GIVE_UP_AFTER_SECONDS))
            ->update(['status' => AiGenerationRequestStatus::Running, 'updated_at' => now()]);

        return $claimed === 1 ? AiGenerationRequest::query()->find($this->requestId) : null;
    }

    private function answer(AiGenerationRequest $request): void
    {
        $person = $request->payload['person'] ?? null;

        try {
            $answer = AnswerPageQuestionAction::run(
                $this->question($request),
                is_int($person) || is_string($person) ? $person : null,
                'page-question-' . $this->requestId,
            );
        } catch (PageQuestionRefusedException $pageQuestionRefusedException) {
            $this->finish(AiGenerationRequestStatus::Failed, ['failures' => array_filter([
                'problem' => $pageQuestionRefusedException->problem->value,
                'explanation' => $pageQuestionRefusedException->explanation,
            ])]);

            return;
        }

        $this->finish(AiGenerationRequestStatus::Completed, ['generated' => $answer->toStore()]);
    }

    private function question(AiGenerationRequest $request): PageQuestionData
    {
        $payload = $request->payload;
        $earlier = [];

        foreach (is_array($payload['earlier'] ?? null) ? $payload['earlier'] : [] as $turn) {
            if (is_array($turn) && is_string($turn['question'] ?? null) && is_string($turn['answer'] ?? null)) {
                $earlier[] = ['question' => $turn['question'], 'answer' => $turn['answer']];
            }
        }

        return new PageQuestionData(
            question: is_string($payload['question'] ?? null) ? $payload['question'] : '',
            page: is_string($payload['page'] ?? null) ? $payload['page'] : '',
            earlier: $earlier,
            siteId: $request->site_id,
            words: array_filter(is_array($payload['words'] ?? null) ? $payload['words'] : [], static fn (mixed $text, int|string $mark): bool => is_string($mark) && is_string($text), ARRAY_FILTER_USE_BOTH),
            finds: ($payload['finds'] ?? null) === true,
        );
    }

    /**
     * The page and the question go as soon as they have been used. A question that was stopped meanwhile has no row, and
     * its answer is dropped.
     *
     * @param  array<string, mixed>  $result
     */
    private function finish(AiGenerationRequestStatus $status, array $result): void
    {
        AiGenerationRequest::query()
            ->whereKey($this->requestId)
            ->where('status', AiGenerationRequestStatus::Running)
            ->first()
            ?->update([...$result, 'status' => $status, 'payload' => [], 'completed_at' => now()]);
    }
}
