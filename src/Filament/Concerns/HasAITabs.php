<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Filament\Concerns;

use Capell\AIOrchestrator\Filament\Pages\AIOrchestratorCapabilityCatalogPage;
use Capell\AIOrchestrator\Filament\Pages\ConnectAiServicePage;
use Capell\AiSpendCaps\Filament\Pages\AiUsagePage;
use Filament\Navigation\NavigationItem;
use Filament\Pages\Enums\SubNavigationPosition;
use Filament\Pages\Page;

/** The tabs shared by AI Orchestrator's admin pages. Someone who may open only one of them sees no tabs. */
trait HasAITabs
{
    public static function getSubNavigationPosition(): SubNavigationPosition
    {
        return SubNavigationPosition::Top;
    }

    /** @return list<NavigationItem> */
    public function getSubNavigation(): array
    {
        $pages = array_filter(
            [ConnectAiServicePage::class, AiUsagePage::class, AIOrchestratorCapabilityCatalogPage::class],
            /** @param class-string<Page> $page */
            static fn (string $page): bool => $page::canAccess(),
        );

        return count($pages) < 2 ? [] : array_values(array_map(
            /** @param class-string<Page> $page */
            static fn (string $page): NavigationItem => NavigationItem::make($page::getNavigationLabel())
                ->icon($page::getNavigationIcon())
                ->url($page::getUrl())
                ->isActiveWhen(static fn (): bool => static::class === $page),
            $pages,
        ));
    }
}
