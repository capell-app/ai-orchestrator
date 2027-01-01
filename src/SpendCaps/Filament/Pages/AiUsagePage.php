<?php

declare(strict_types=1);

namespace Capell\AiSpendCaps\Filament\Pages;

use BackedEnum;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\AIOrchestrator\Filament\Concerns\HasAITabs;
use Capell\AiSpendCaps\Actions\BuildSpendReportAction;
use Capell\AiSpendCaps\Actions\ResolveSpendReportLabelsAction;
use Capell\AiSpendCaps\Data\SpendReportData;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Core\Contracts\Permissions\UserAccess;
use Carbon\CarbonImmutable;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Support\Str;
use Override;

final class AiUsagePage extends Page
{
    use HasAITabs;

    public const string VIEW_PERMISSION = 'View:AiUsagePage';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChartBar;

    protected static ?string $slug = 'ai-spend-caps/usage';

    protected string $view = 'capell-ai-orchestrator::filament.pages.usage';

    #[Override]
    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof Authenticatable) {
            return false;
        }

        if (resolve(UserAccess::class)->isGlobalAdministrator($user)) {
            return true;
        }

        return CapellAbility::allowsFor($user, self::VIEW_PERMISSION);
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-ai-orchestrator::spend-caps.usage_navigation_label');
    }

    /** Opened from the tab on the AI Orchestrator page, so AI has one menu item. */
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return false;
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-ai-orchestrator::spend-caps.usage_title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-ai-orchestrator::spend-caps.usage_subheading');
    }

    public function report(): SpendReportData
    {
        $start = CarbonImmutable::now()->startOfMonth();

        return BuildSpendReportAction::run($start, $start->addMonth());
    }

    /**
     * The usage tables, each as a list of label and amount so two people with the same name stay separate rows.
     *
     * @return array<string, list<array{label: string, amount: float}>>
     */
    public function tables(): array
    {
        $report = $this->report();
        $users = ResolveSpendReportLabelsAction::run($report->byUser, ResolveSpendReportLabelsAction::USERS);
        $sites = ResolveSpendReportLabelsAction::run($report->bySite, ResolveSpendReportLabelsAction::SITES);
        $rows = static fn (array $spend, array $labels): array => array_map(
            static fn (string|int $key, float $amount): array => ['label' => $labels[(string) $key] ?? (string) $key, 'amount' => $amount],
            array_keys($spend),
            array_values($spend),
        );

        return [
            'usage_by_capability' => $rows($report->byCapability, $this->actionNames(array_keys($report->byCapability))),
            'usage_by_user' => $rows($report->byUser, $users),
            'usage_by_site' => $rows($report->bySite, $sites),
        ];
    }

    public function budget(): float
    {
        return resolve(SpendCapSettings::class)->monthly_budget;
    }

    public function currency(): string
    {
        $currency = config('capell-ai-spend-caps.currency', 'USD');

        return is_string($currency) ? $currency : 'USD';
    }

    /**
     * @param  list<int|string>  $actions
     * @return array<string, string>
     */
    private function actionNames(array $actions): array
    {
        $names = [];

        foreach ($actions as $action) {
            $action = (string) $action;
            $names[$action] = match ($action) {
                'SuggestPageTitlesAction' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_titles'),
                'SuggestMetaDescriptionsAction' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_meta_descriptions'),
                'GeneratorPageContentAction' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_content'),
                'RewriteContentAction' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_rewrite'),
                'page_question' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_page_question'),
                'managed_generation' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_managed'),
                'cut_off_generation' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_cut_off'),
                'lost_generation' => (string) __('capell-ai-orchestrator::spend-caps.usage_action_lost'),
                default => Str::headline($action),
            };
        }

        return $names;
    }
}
