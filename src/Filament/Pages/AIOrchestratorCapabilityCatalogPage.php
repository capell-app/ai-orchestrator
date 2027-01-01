<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Filament\Pages;

use BackedEnum;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\Admin\Support\Permissions\CapellAbility;
use Capell\AIOrchestrator\Contracts\AIOrchestratorModule;
use Capell\AIOrchestrator\Data\AIOrchestratorCapabilityData;
use Capell\AIOrchestrator\Filament\Concerns\HasAITabs;
use Capell\AIOrchestrator\Support\AIOrchestratorModuleRegistry;
use Capell\AiSpendCaps\Filament\Pages\AiUsagePage;
use Capell\Core\Contracts\Permissions\UserAccess;
use Capell\Core\Enums\Install\InstallMode;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Override;

final class AIOrchestratorCapabilityCatalogPage extends Page
{
    use HasAITabs;

    public const string VIEW_PERMISSION = 'View:AIOrchestratorCapabilityCatalogPage';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?string $slug = 'ai-orchestrator/capability-catalog';

    /** Its own flag: the inherited one is shared, so another package hiding its page would hide this one too. */
    protected static bool $shouldRegisterNavigation = true;

    protected static ?int $navigationSort = 60;

    protected string $view = 'capell-ai-orchestrator::filament.pages.capability-catalog';

    /**
     * The owner, and in Capell's own admin whoever was given the right to this screen or to AI usage, which opens from
     * its tab. An Editor or an Author has neither.
     */
    #[Override]
    public static function canAccess(): bool
    {
        $user = auth()->user();

        if (! $user instanceof Authenticatable || ! parent::canAccess()) {
            return false;
        }

        return resolve(UserAccess::class)->isGlobalAdministrator($user)
            || (! InstallMode::isEmbedded() && (CapellAbility::allowsFor($user, self::VIEW_PERMISSION) || AiUsagePage::canAccess()));
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-ai-orchestrator::package.catalog_navigation_label');
    }

    /** AI has one menu item. Whoever may connect a service gets that screen, and this one as its tab. */
    #[Override]
    public static function shouldRegisterNavigation(): bool
    {
        return self::$shouldRegisterNavigation && ! ConnectAiServicePage::canAccess();
    }

    /** @return list<string> */
    #[Override]
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), AiUsagePage::getRouteName()];
    }

    /** Sits beside the AI settings, which open from Extensions, so the Settings menu stays within its item limit. */
    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return ExtensionsPage::canAccess() ? ExtensionsPage::getNavigationLabel() : null;
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    /** @return array{section: string, about: string} how Capell's Settings screen lists this screen */
    public static function settingsScreen(): array
    {
        return ['section' => 'extensions', 'about' => (string) __('capell-ai-orchestrator::package.settings_screen_about')];
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-ai-orchestrator::package.catalog_title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-ai-orchestrator::package.catalog_subheading');
    }

    /**
     * @return list<array{moduleKey: string, moduleLabel: string, key: string, label: string, description: string, approvalLevel: string, requiredAbility: string|null, actionClass: string}>
     */
    public function capabilities(): array
    {
        return array_values(collect(resolve(AIOrchestratorModuleRegistry::class)->modules())
            ->flatMap(
                fn (AIOrchestratorModule $module): array => array_map(
                    fn (AIOrchestratorCapabilityData $capability): array => [
                        'moduleKey' => $module->key(),
                        'moduleLabel' => $module->label(),
                        'key' => $capability->key,
                        'label' => $capability->label,
                        'description' => $capability->description,
                        'approvalLevel' => $capability->approvalLevel->value,
                        'requiredAbility' => $capability->requiredAbility,
                        'actionClass' => $capability->actionClass,
                    ],
                    $module->capabilities(),
                ),
            )
            ->values()
            ->all());
    }
}
