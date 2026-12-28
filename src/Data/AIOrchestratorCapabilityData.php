<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Data;

use Capell\AIOrchestrator\Enums\AIOrchestratorApprovalLevel;
use Spatie\LaravelData\Data;

class AIOrchestratorCapabilityData extends Data
{
    /**
     * @param  class-string  $actionClass
     * @param  string|null  $requiredAbility  the Gate ability checked with the run, which must also check the site of any record the run names; without one only a trusted internal run is allowed
     */
    public function __construct(
        public string $key,
        public string $label,
        public string $description,
        public string $actionClass,
        public AIOrchestratorApprovalLevel $approvalLevel = AIOrchestratorApprovalLevel::Draft,
        public ?string $requiredAbility = null,
    ) {}
}
