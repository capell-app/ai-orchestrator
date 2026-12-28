<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions\PageQuestions;

use Capell\AIOrchestrator\Support\Ai\PageQuestionRows;
use Illuminate\Contracts\Auth\Authenticatable;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;

/**
 * Forgets somebody's own question. A worker that has not begun makes no call, and one that has finds nowhere to put
 * the answer. The provider may still charge for that one, so its tokens count towards the limits.
 *
 * @method static void run(Authenticatable $person, int $questionId)
 */
final class StopPageQuestionAction
{
    use AsFake;
    use AsObject;

    public function handle(Authenticatable $person, int $questionId): void
    {
        PageQuestionRows::of($person)->whereKey($questionId)->delete();
    }
}
