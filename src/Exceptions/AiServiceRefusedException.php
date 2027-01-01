<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Exceptions;

use Capell\AIOrchestrator\Enums\AiServiceProblem;
use Capell\Core\Contracts\TellsPeopleWhy;
use RuntimeException;
use Throwable;

/** The AI service did not take the request. The message is shown to the person who asked. */
final class AiServiceRefusedException extends RuntimeException implements TellsPeopleWhy
{
    public function __construct(
        public readonly AiServiceProblem $problem,
        public readonly string $service,
        public readonly string $model,
        ?Throwable $previous = null,
    ) {
        parent::__construct((string) match ($problem) {
            AiServiceProblem::KeyRefused => __('capell-ai-orchestrator::package.service_problem_key_refused', $this->translationParameters()),
            AiServiceProblem::ModelUnknown => __('capell-ai-orchestrator::package.service_problem_model_unknown', $this->translationParameters()),
            AiServiceProblem::LimitUsedUp => __('capell-ai-orchestrator::package.service_problem_limit_used_up', $this->translationParameters()),
            AiServiceProblem::NoCredit => __('capell-ai-orchestrator::package.service_problem_no_credit', $this->translationParameters()),
            AiServiceProblem::Busy => __('capell-ai-orchestrator::package.service_problem_busy', $this->translationParameters()),
            AiServiceProblem::Other => __('capell-ai-orchestrator::package.service_problem_other'),
        }, previous: $previous);
    }

    public function whyForPeople(): string
    {
        return $this->getMessage();
    }

    public function translationKey(): string
    {
        return 'capell-ai-orchestrator::package.service_problem_' . $this->problem->value;
    }

    /** @return array{service: string, model: string} */
    public function translationParameters(): array
    {
        return ['service' => $this->service, 'model' => $this->model];
    }
}
