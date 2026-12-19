<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Data;

use Carbon\CarbonImmutable;

final readonly class SpendReportData
{
    /**
     * @param  array<string, float>  $byCapability  Action key => estimated spend.
     * @param  array<string, float>  $byUser  User id (or "system") => estimated spend.
     * @param  array<string, float>  $bySite  Site id (or "none") => estimated spend.
     */
    public function __construct(
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public float $total,
        public array $byCapability,
        public array $byUser,
        public array $bySite,
    ) {}
}
