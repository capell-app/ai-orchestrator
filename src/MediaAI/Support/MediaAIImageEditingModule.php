<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\AIOrchestrator\Contracts\AIOrchestratorModule;
use Capell\AIOrchestrator\Data\AIOrchestratorCapabilityData;
use Capell\AIOrchestrator\Enums\AIOrchestratorApprovalLevel;
use Capell\MediaAI\Actions\RunImageEditingCapabilityAction;

/** Registers the Doctor image capability that the first-party image editing provider serves. */
final readonly class MediaAIImageEditingModule implements AIOrchestratorModule
{
    public const string DOCTOR_IMAGE_ABILITY = 'capell-media-ai.doctor-image';

    public function __construct(
        private string $moduleKey,
        private string $capabilityKey,
    ) {}

    public function key(): string
    {
        return $this->moduleKey;
    }

    public function label(): string
    {
        return (string) __('capell-ai-orchestrator::media-ai.module_label');
    }

    /**
     * @return array<int, AIOrchestratorCapabilityData>
     */
    public function capabilities(): array
    {
        return [
            new AIOrchestratorCapabilityData(
                key: $this->capabilityKey,
                label: (string) __('capell-ai-orchestrator::media-ai.doctor_image'),
                description: (string) __('capell-ai-orchestrator::media-ai.doctor_image_description'),
                actionClass: RunImageEditingCapabilityAction::class,
                approvalLevel: AIOrchestratorApprovalLevel::Draft,
                requiredAbility: self::DOCTOR_IMAGE_ABILITY,
            ),
        ];
    }
}
