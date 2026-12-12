<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Illuminate\Support\Facades\Cache;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Testing\TextResponseFake;

/** The engine as the container builds it after an admin saves the API key in AI settings. */
function providerWithSavedApiKey(string $key): PrismProvider
{
    test()->registerAndMigrateSettings(
        ['2026_05_10_190871_01_create_ai-orchestrator_settings'],
        dirname(__DIR__, 3) . '/database/settings',
    );

    $settings = resolve(AIOrchestratorSettings::class);
    $settings->ai_provider = 'openai';
    $settings->ai_api_key = $key;
    $settings->save();

    // No key in the host's own Prism configuration: the saved key is the only one.
    config(['prism.providers.openai.api_key' => '']);
    Cache::flush();
    app()->instance('prism', new \Prism\Prism\Prism);
    app()->forgetInstance(AIOrchestratorRuntimeSettingsData::class);
    app()->forgetInstance(PrismProvider::class);

    return resolve(PrismProvider::class);
}

it('sends the API key saved in AI settings to the provider', function (): void {
    $provider = providerWithSavedApiKey('sk-saved-in-admin');
    $fake = Prism::fake([TextResponseFake::make()->withText('Hello')]);

    $provider->chat(['messages' => [['role' => 'user', 'content' => 'Say hello']], 'max_tokens' => 20]);

    $fake->assertProviderConfig(['api_key' => 'sk-saved-in-admin']);
});

it('counts the API key saved in AI settings as the provider credentials', function (): void {
    expect(providerWithSavedApiKey('sk-saved-in-admin')->hasCredentials())->toBeTrue()
        ->and(providerWithSavedApiKey('')->hasCredentials())->toBeFalse();
});
