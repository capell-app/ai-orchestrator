<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettingsRepository;
use Illuminate\Config\Repository;
use Spatie\LaravelSettings\LaravelSettingsServiceProvider;

// A fresh `artisan config:cache` boot registered this provider before
// spatie/laravel-settings merged its defaults. Writing the repository during
// registration created `settings` with only this key, and the shallow
// mergeConfigFrom then dropped the `database` repository for the whole boot.
/** Replace the config with one where spatie has not merged `settings` yet. */
function withoutSettingsConfig(): void
{
    $items = config()->all();
    unset($items['settings']);
    app()->instance('config', new Repository($items));
}

it('does not write settings config while providers are still registering', function (): void {
    withoutSettingsConfig();

    (new AIOrchestratorServiceProvider(app()))->registeringPackage();

    expect(config()->has('settings'))->toBeFalse();
});

// Catches: Core listing this settings class in a boot where the provider never registered the repository, which made
// every Core settings migration fail with "unknown settings repository".
it('falls back to the default repository until the provider has registered its own', function (): void {
    $repositories = (array) config('settings.repositories');
    unset($repositories['ai-orchestrator']);
    config()->set('settings.repositories', $repositories);

    expect(AIOrchestratorSettings::repository())->toBeNull();

    (new AIOrchestratorServiceProvider(app()))->registerSettingsRepository();

    expect(AIOrchestratorSettings::repository())->toBe('ai-orchestrator');
});

// Catches: a normal boot quietly binding the settings to the plain database repository, which would lose the tolerant read
// of an API key stored before encryption was enabled.
it('reads the settings through its own repository on a booted application', function (): void {
    expect(AIOrchestratorSettings::repository())->toBe('ai-orchestrator')
        ->and(app(AIOrchestratorSettings::class)->getRepository())->toBeInstanceOf(AIOrchestratorSettingsRepository::class);
});

it('adds its repository without replacing the database repository', function (): void {
    $database = config('settings.repositories.database');

    if (! is_array($database) || $database === []) {
        throw new RuntimeException('spatie/laravel-settings did not provide a database repository.');
    }

    (new AIOrchestratorServiceProvider(app()))->registerSettingsRepository();

    expect(config('settings.repositories.database'))->toBe($database)
        ->and(config('settings.repositories.ai-orchestrator'))->toBe([
            ...$database,
            'type' => AIOrchestratorSettingsRepository::class,
        ]);
});

it('keeps the database repository when spatie merges its defaults after this provider registers', function (): void {
    withoutSettingsConfig();

    (new AIOrchestratorServiceProvider(app()))->registeringPackage();
    (new LaravelSettingsServiceProvider(app()))->register();

    expect(config('settings.repositories.database'))->toBeArray()->not->toBeEmpty();
});
