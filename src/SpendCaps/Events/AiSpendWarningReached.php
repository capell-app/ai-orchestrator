<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Events;

final readonly class AiSpendWarningReached
{
    public function __construct(
        public float $spend,
        public float $budget,
        public int $percent,
    ) {}
}
