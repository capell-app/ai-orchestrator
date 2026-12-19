<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\ResolveExtensionAssetPathAction;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    // Marketplace thumbnail decoding is unrelated to the settings form.
    app()->instance(ResolveExtensionAssetPathAction::class, Mockery::mock(new ResolveExtensionAssetPathAction)->shouldReceive('handle')->andReturn(null)->getMock());
    $this->actingAsAdmin();
});

function aiSettingsScreen(): Testable
{
    return Livewire::withQueryParams(['manage' => 'capell-app/ai-orchestrator', 'surface' => 'ai-orchestrator'])
        ->test(ExtensionsPage::class)
        ->assertSuccessful();
}

it('opens the AI settings from the Extensions screen and saves the spend limit', function (): void {
    aiSettingsScreen()
        ->assertMountedActionModalSee(__('capell-ai-orchestrator::package.settings_surface'))
        ->assertMountedActionModalSee(__('capell-ai-orchestrator::package.settings_media_ai'))
        ->assertMountedActionModalSee(__('capell-ai-orchestrator::spend-caps.settings_monthly_budget'))
        ->fillForm(['prompts.spend_monthly_budget' => 250, 'prompts.spend_warning_email' => 'owner@example.test'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(__('capell-admin::message.settings_saved'));

    $limits = resolve(SpendCapSettings::class);

    expect($limits->monthly_budget)->toBe(250.0)
        ->and($limits->hard_stop)->toBeTrue()
        ->and($limits->warning_percent)->toBe(80)
        ->and($limits->warning_email)->toBe('owner@example.test');
});

it('keeps the wording of an AI feature that is switched off', function (): void {
    $before = resolve(AIOrchestratorSettings::class)->prompts;

    aiSettingsScreen()
        ->fillForm(['prompts.title_generation' => false])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $settings = resolve(AIOrchestratorSettings::class);
    $settings->refresh();

    expect($settings->prompts)->toMatchArray(['title_generation' => false])->toMatchArray(array_intersect_key($before, array_flip(['title_generation_system', 'title_generation_user_template', 'content_generation_system'])));
});
