<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Assistant;

use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use Capell\AIOrchestrator\Support\Ai\AiConnection;

/** What the assistant says when it has no answer, on every screen it stands on. */
final class AssistantWords
{
    public static function problem(PageQuestionProblem $problem, ?string $explanation = null): string
    {
        return $explanation ?? (string) __('capell-ai-orchestrator::assistant.problem_' . $problem->value);
    }

    /** The key or the monthly limit went away while the panel was open. */
    public static function gone(): string
    {
        return self::problem(AiConnection::needsMonthlyLimit() ? PageQuestionProblem::NoMonthlyLimit : PageQuestionProblem::NotConnected);
    }
}
