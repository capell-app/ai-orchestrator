<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Exceptions;

use Capell\AIOrchestrator\Enums\PageQuestionProblem;
use RuntimeException;
use Throwable;

final class PageQuestionRefusedException extends RuntimeException
{
    /** @param string|null $explanation What the person reads when the reason depends on the site, such as which limit is reached. */
    public function __construct(
        public readonly PageQuestionProblem $problem,
        public readonly ?string $explanation = null,
        ?Throwable $previous = null,
    ) {
        parent::__construct('The question about the page was not answered: ' . $problem->value, previous: $previous);
    }
}
