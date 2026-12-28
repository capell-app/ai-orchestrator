<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions\PageQuestions;

use Capell\AIOrchestrator\Data\PageQuestions\PageAnswerData;
use Capell\AIOrchestrator\Enums\AiGenerationRequestStatus;
use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use Capell\AIOrchestrator\Models\AiGenerationRequest;
use Capell\AIOrchestrator\Support\Ai\PageQuestionRows;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * The answer to somebody's own question. It is deleted as it is handed over: the screen that asked is the only place
 * that keeps it.
 *
 * @method static PageAnswerData run(Authenticatable $person, int $questionId)
 */
final class ReadPageAnswerAction
{
    use AsFake;
    use AsObject;

    public function handle(Authenticatable $person, int $questionId): PageAnswerData
    {
        $request = PageQuestionRows::of($person)->whereKey($questionId)->first();

        if (! $request instanceof AiGenerationRequest) {
            return PageAnswerData::without(PageQuestionProblem::NoAnswer);
        }

        $isOpen = in_array($request->status, [AiGenerationRequestStatus::Queued, AiGenerationRequestStatus::Running], true);

        if ($isOpen && $request->created_at?->gt(now()->subSeconds(PageQuestionRows::GIVE_UP_AFTER_SECONDS)) === true) {
            return PageAnswerData::waiting();
        }

        PageQuestionRows::of($person)->whereKey($questionId)->delete();

        if ($request->status === AiGenerationRequestStatus::Completed) {
            return PageAnswerData::fromStored($request->generated);
        }

        return PageAnswerData::without(
            PageQuestionProblem::tryFrom($request->failures['problem'] ?? '') ?? PageQuestionProblem::NoAnswer,
            $request->failures['explanation'] ?? null,
        );
    }
}
