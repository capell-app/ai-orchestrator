<?php

declare(strict_types=1);

use Capell\Admin\Support\Notifications\FailureReason;
use Capell\AIOrchestrator\Enums\AiServiceProblem;
use Capell\AIOrchestrator\Exceptions\AiServiceRefusedException;

/* Bug caught: a key without credit was shown as a fault of Capell with a reference, and nobody read what to do. */
it('tells the person what the AI service said is wrong', function (AiServiceProblem $problem): void {
    $exception = new AiServiceRefusedException($problem, 'OpenAI', 'a-model', new RuntimeException('Internal detail'));
    $reason = FailureReason::of($exception);

    expect($reason->reference)->toBeNull()
        ->and($reason->sentence)->toBe($exception->getMessage())->not->toContain('Internal detail');
})->with(AiServiceProblem::cases());
