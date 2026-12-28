<?php

declare(strict_types=1);

use Capell\Admin\Actions\Extensions\ResolveExtensionAssetPathAction;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Core\Facades\CapellCore;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Filament\Actions\Testing\TestAction;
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

/** @param array<string, float|int> $prompts */
function savedAiSettings(string $key, array $prompts = []): void
{
    config(['prism.providers.openai.api_key' => '']);
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->ai_api_key = $key;
    $settings->prompts = [...$settings->prompts, ...$prompts];
    $settings->save();
    app()->forgetInstance(AIOrchestratorRuntimeSettingsData::class);
    app()->forgetInstance(PrismProvider::class);
}

it('fills in a monthly limit of 10 when the first key is typed, and shows it before saving', function (array $prompts): void {
    savedAiSettings('', $prompts);

    aiSettingsScreen()
        ->fillForm(['ai_api_key' => 'sk-first'])
        ->assertSchemaStateSet(['prompts.spend_monthly_budget' => 10])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    $settings = resolve(AIOrchestratorSettings::class);
    $settings->refresh();
    $limits = resolve(SpendCapSettings::class);

    expect($limits->monthly_budget)->toBe(10.0)
        ->and($limits->hard_stop)->toBeTrue()
        ->and($settings->ai_api_key)->toBe('sk-first');
})->with([
    'nobody has saved a limit' => [[]],
    'the screen was saved before with its empty limit' => [['spend_monthly_budget' => 0]],
]);

it('fills in the limit for the first paid key of a site that used its own Ollama', function (): void {
    savedAiSettings('');
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->ai_provider = 'ollama';
    $settings->save();
    config(['prism.providers.ollama.url' => 'http://localhost:11434']);

    aiSettingsScreen()
        ->fillForm(['ai_provider' => 'openai', 'ai_api_key' => 'sk-first'])
        ->callMountedAction()
        ->assertHasNoActionErrors();

    expect(resolve(SpendCapSettings::class)->monthly_budget)->toBe(10.0);
});

it('keeps the limit an owner chose', function (string $savedKey, float $saved, array $typed, float $expected): void {
    savedAiSettings($savedKey, ['spend_monthly_budget' => $saved]);

    $screen = aiSettingsScreen()->fillForm(['ai_api_key' => 'sk-new']);

    if ($typed !== []) {
        $screen->fillForm($typed);
    }

    $screen->callMountedAction()->assertHasNoActionErrors();

    expect(resolve(SpendCapSettings::class)->monthly_budget)->toBe($expected);
})->with([
    'an amount saved before the key' => ['', 25.0, [], 25.0],
    'no limit, typed after the key' => ['', 0.0, ['prompts.spend_monthly_budget' => 0], 0.0],
    'no limit, and the key is replaced' => ['sk-old', 0.0, [], 0.0],
]);

it('sets no limit when the screen is saved without a key', function (): void {
    savedAiSettings('');

    aiSettingsScreen()->fillForm(['prompts.media_ai' => true])->callMountedAction()->assertHasNoActionErrors();

    expect(resolve(SpendCapSettings::class)->monthly_budget)->toBe(0.0);
});

it('says that the assistant needs a budget where a key is there without one, and changes nothing before saving', function (): void {
    // Bug caught: a key from before the first budget, or from the server's configuration, left the site without a limit and nobody was told.
    CapellCore::registerPackage('capell-app/layout-builder', path: dirname(__DIR__, 4) . '/layout-builder');
    CapellCore::forcePackageInstalled('capell-app/layout-builder');
    $notice = __('capell-ai-orchestrator::spend-caps.settings_assistant_needs_budget');
    savedAiSettings('');
    aiSettingsScreen()->assertMountedActionModalDontSee($notice);

    savedAiSettings('sk-old', ['spend_monthly_budget' => 0]);
    $screen = aiSettingsScreen()->assertMountedActionModalSee([$notice, '10 USD'])
        ->callAction(TestAction::make('useFirstBudget')->schemaComponent('prompts.assistantNeedsBudget'))
        ->assertSchemaStateSet(['prompts.spend_monthly_budget' => 10])
        ->assertMountedActionModalDontSee($notice);
    expect(resolve(SpendCapSettings::class)->monthly_budget)->toBe(0.0);

    $screen->callMountedAction()->assertHasNoActionErrors();
    expect(resolve(SpendCapSettings::class)->monthly_budget)->toBe(10.0);
});
