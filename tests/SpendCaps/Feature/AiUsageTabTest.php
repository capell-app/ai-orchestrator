<?php

declare(strict_types=1);

use Capell\Admin\Facades\CapellAdmin;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\AIOrchestrator\Filament\Pages\AIOrchestratorCapabilityCatalogPage;
use Capell\AIOrchestrator\Filament\Pages\ConnectAiServicePage;
use Capell\AiSpendCaps\Filament\Pages\AiUsagePage;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Navigation\NavigationItem;
use Illuminate\Auth\GenericUser;
use Illuminate\Support\Facades\Route;

uses(CreatesAdminUser::class);

/** This test app has no admin routes, so the tabs get stand-ins to link to. */
function aiPageRoutes(): void
{
    foreach ([ConnectAiServicePage::class, AIOrchestratorCapabilityCatalogPage::class, AiUsagePage::class] as $page) {
        Route::get('/admin/' . $page::getSlug(), static fn (): string => '')->name($page::getRouteName());
    }

    Route::getRoutes()->refreshNameLookups();
}

it('gives the AI usage page an address in the admin', function (): void {
    expect(CapellAdmin::getAdminSurfaceRegistry()->pages())->toContain(AiUsagePage::class);
});

it('opens AI usage from a tab, so AI has one menu item', function (ConnectAiServicePage|AIOrchestratorCapabilityCatalogPage|AiUsagePage $page): void {
    aiPageRoutes();
    $this->actingAsAdmin();

    $tabs = array_map(static fn (NavigationItem $item): mixed => $item->getLabel(), $page->getSubNavigation());

    expect($tabs)->toEqualCanonicalizing([ConnectAiServicePage::getNavigationLabel(), AiUsagePage::getNavigationLabel(), AIOrchestratorCapabilityCatalogPage::getNavigationLabel()])
        ->and(ConnectAiServicePage::shouldRegisterNavigation())->toBeTrue()
        ->and(AIOrchestratorCapabilityCatalogPage::shouldRegisterNavigation())->toBeFalse()
        ->and(AiUsagePage::shouldRegisterNavigation())->toBeFalse();
})->with([
    'connect a service' => [fn (): ConnectAiServicePage => new ConnectAiServicePage],
    'capability catalogue' => [fn (): AIOrchestratorCapabilityCatalogPage => new AIOrchestratorCapabilityCatalogPage],
    'AI usage' => [fn (): AiUsagePage => new AiUsagePage],
]);

it('sits under Extensions in the menu, and stays reachable without access to Extensions', function (): void {
    $this->actingAsAdmin();

    expect(AIOrchestratorCapabilityCatalogPage::getNavigationGroup())->toBe(ExtensionsPage::getNavigationGroup())
        ->and(AIOrchestratorCapabilityCatalogPage::getNavigationParentItem())->toBe(ExtensionsPage::getNavigationLabel());

    $this->actingAs(new class(['id' => 9]) extends GenericUser
    {
        public function can(string $ability): bool
        {
            return false;
        }
    });

    expect(AIOrchestratorCapabilityCatalogPage::getNavigationParentItem())->toBeNull();
});

it('shows no tabs to someone who may not see AI usage', function (): void {
    $this->actingAs(new class(['id' => 9]) extends GenericUser
    {
        public function can(string $ability): bool
        {
            return false;
        }
    });

    expect((new AIOrchestratorCapabilityCatalogPage)->getSubNavigation())->toBe([]);
});
