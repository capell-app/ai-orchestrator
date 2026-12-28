<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Actions\RegisterAIOrchestratorModuleAction;
use Capell\AIOrchestrator\Filament\Pages\AIOrchestratorCapabilityCatalogPage;
use Capell\AIOrchestrator\Tests\Fixtures\Autoload\AIOrchestratorModuleFixture;
use Capell\AIOrchestrator\Tests\Fixtures\Autoload\AIOrchestratorRunActionFixture;
use Capell\AiSpendCaps\Filament\Pages\AiUsagePage;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Livewire;
use Spatie\Permission\Models\Permission;

uses(CreatesAdminUser::class);

it('lists registered capabilities for admin catalog review', function (): void {
    RegisterAIOrchestratorModuleAction::run(new AIOrchestratorModuleFixture(
        moduleKey: 'catalog-module',
        capabilityKey: 'catalog-capability',
        requiredAbility: 'ai-orchestrator.catalog-run',
    ));

    $rows = (new AIOrchestratorCapabilityCatalogPage)->capabilities();

    expect($rows)->toContain([
        'moduleKey' => 'catalog-module',
        'moduleLabel' => 'Test module',
        'key' => 'catalog-capability',
        'label' => 'Test capability',
        'description' => 'Create a test AI Orchestrator result.',
        'approvalLevel' => 'draft',
        'requiredAbility' => 'ai-orchestrator.catalog-run',
        'actionClass' => AIOrchestratorRunActionFixture::class,
    ]);
});

it('exposes translated catalog navigation metadata', function (): void {
    $page = new AIOrchestratorCapabilityCatalogPage;

    expect(AIOrchestratorCapabilityCatalogPage::getNavigationLabel())->toBe('AI Orchestrator')
        ->and($page->getTitle())->toBe(__('capell-ai-orchestrator::package.catalog_title'))
        ->and($page->getSubheading())->toContain('registered AI modules');
});

it('opens for the owner and for somebody given the right, and for nobody else', function (): void {
    expect(AIOrchestratorCapabilityCatalogPage::canAccess())->toBeFalse();

    test()->actingAsUser();
    expect(AIOrchestratorCapabilityCatalogPage::canAccess())->toBeFalse();
    Livewire::test(AIOrchestratorCapabilityCatalogPage::class)->assertForbidden();

    foreach (['View:AIOrchestratorCapabilityCatalogPage', AiUsagePage::VIEW_PERMISSION] as $permission) {
        Permission::findOrCreate($permission, 'web');
        test()->actingAs(test()->createUserWithPermission($permission));
        expect(AIOrchestratorCapabilityCatalogPage::canAccess())->toBeTrue();
    }

    test()->actingAsAdmin();
    expect(AIOrchestratorCapabilityCatalogPage::canAccess())->toBeTrue();
});
