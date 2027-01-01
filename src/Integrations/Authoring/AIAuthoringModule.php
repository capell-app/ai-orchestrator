<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Integrations\Authoring;

use Capell\AIOrchestrator\Contracts\AIOrchestratorModule;
use Capell\AIOrchestrator\Data\AIOrchestratorCapabilityData;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AIOrchestrator\Enums\AIOrchestratorApprovalLevel;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\GenerateContentCapabilityAction;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\RewriteContentCapabilityAction;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\SuggestMetaDescriptionCapabilityAction;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\SuggestTitleCapabilityAction;
use Capell\Core\Models\Page;
use Capell\Core\Support\Permissions\PermissionTeamContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

class AIAuthoringModule implements AIOrchestratorModule
{
    /** The person may edit the page the text is for, or add pages when it is for a new one. */
    public const string WRITE_ABILITY = 'capell-ai-orchestrator.write-content';

    /**
     * The permission is read in the page's own site, because the run may happen in a queue
     * where no site is selected.
     */
    public static function allowsWriting(mixed $user, mixed $run): bool
    {
        if (! $user instanceof Authenticatable || ! $run instanceof AIOrchestratorRunData) {
            return false;
        }

        $pageId = $run->context['pageId'] ?? null;
        $siteId = $run->context['siteId'] ?? null;
        $page = null;

        if ($pageId !== null) {
            $page = is_int($pageId) || is_string($pageId)
                ? Page::query()->withoutGlobalScopes()->find($pageId)
                : null;

            if (! $page instanceof Page) {
                return false;
            }

            $siteId = $page->getAttribute('site_id');
        }

        return PermissionTeamContext::run(
            is_numeric($siteId) ? (int) $siteId : null,
            static fn (): bool => $page instanceof Page
                ? Gate::forUser($user)->allows('update', $page)
                : Gate::forUser($user)->allows('create', Page::class),
            $user instanceof Model ? $user : null,
        );
    }

    public function key(): string
    {
        return 'ai-authoring';
    }

    public function label(): string
    {
        return (string) __('capell-ai-orchestrator::package.authoring_module');
    }

    /**
     * @return array<int, AIOrchestratorCapabilityData>
     */
    public function capabilities(): array
    {
        return [
            new AIOrchestratorCapabilityData(
                key: 'suggest-title',
                label: (string) __('capell-ai-orchestrator::package.authoring_suggest_title'),
                description: (string) __('capell-ai-orchestrator::package.authoring_suggest_title_info'),
                actionClass: SuggestTitleCapabilityAction::class,
                approvalLevel: AIOrchestratorApprovalLevel::Draft,
                requiredAbility: self::WRITE_ABILITY,
            ),
            new AIOrchestratorCapabilityData(
                key: 'generate-content',
                label: (string) __('capell-ai-orchestrator::package.authoring_generate_content'),
                description: (string) __('capell-ai-orchestrator::package.authoring_generate_content_info'),
                actionClass: GenerateContentCapabilityAction::class,
                approvalLevel: AIOrchestratorApprovalLevel::Draft,
                requiredAbility: self::WRITE_ABILITY,
            ),
            new AIOrchestratorCapabilityData(
                key: 'suggest-meta-description',
                label: (string) __('capell-ai-orchestrator::package.authoring_suggest_meta_description'),
                description: (string) __('capell-ai-orchestrator::package.authoring_suggest_meta_description_info'),
                actionClass: SuggestMetaDescriptionCapabilityAction::class,
                approvalLevel: AIOrchestratorApprovalLevel::Draft,
                requiredAbility: self::WRITE_ABILITY,
            ),
            new AIOrchestratorCapabilityData(
                key: 'rewrite-content',
                label: (string) __('capell-ai-orchestrator::package.authoring_rewrite_content'),
                description: (string) __('capell-ai-orchestrator::package.authoring_rewrite_content_info'),
                actionClass: RewriteContentCapabilityAction::class,
                approvalLevel: AIOrchestratorApprovalLevel::Draft,
                requiredAbility: self::WRITE_ABILITY,
            ),
        ];
    }
}
