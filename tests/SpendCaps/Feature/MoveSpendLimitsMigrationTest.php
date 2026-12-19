<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Models\CapellExtension;
use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;

function savedSpendCaps(?ExtensionStatusEnum $status): void
{
    $migrator = resolve(SettingsMigrator::class);

    foreach (['monthly_budget' => 120.0, 'per_user_daily_limit' => 4.5, 'hard_stop' => false, 'warning_percent' => 70, 'warning_email' => 'owner@example.test'] as $name => $value) {
        $migrator->add('ai-spend-caps.' . $name, $value);
    }

    if ($status instanceof ExtensionStatusEnum) {
        CapellExtension::query()->create(['composer_name' => 'capell-app/ai-spend-caps', 'name' => 'AI Spend Caps', 'status' => $status, 'installed_at' => now()]);
    }
}

function moveSpendLimits(): void
{
    $migration = require dirname(__DIR__, 3) . '/database/settings/2026_12_17_000001_01_move_spend_limits_into_ai_orchestrator_settings.php';
    throw_unless($migration instanceof SettingsMigration, RuntimeException::class, 'Expected a settings migration.');
    $migration->up();
    app()->forgetInstance(AIOrchestratorSettings::class);
}

it('keeps the limits a site had saved and clears the old package record', function (): void {
    savedSpendCaps(ExtensionStatusEnum::Enabled);
    $before = resolve(AIOrchestratorSettings::class)->prompts;

    moveSpendLimits();

    $limits = resolve(SpendCapSettings::class);

    expect($limits->monthly_budget)->toBe(120.0)
        ->and($limits->per_user_daily_limit)->toBe(4.5)
        ->and($limits->hard_stop)->toBeFalse()
        ->and($limits->warning_percent)->toBe(70)
        ->and($limits->warning_email)->toBe('owner@example.test')
        ->and(resolve(AIOrchestratorSettings::class)->prompts)->toMatchArray($before)
        ->and(resolve(SettingsMigrator::class)->exists('ai-spend-caps.monthly_budget'))->toBeFalse()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/ai-spend-caps')->exists())->toBeFalse();

    // Running it again changes nothing.
    moveSpendLimits();
    expect(resolve(SpendCapSettings::class)->monthly_budget)->toBe(120.0);
});

it('does not start limiting a site that had AI Spend Caps turned off', function (?ExtensionStatusEnum $status): void {
    savedSpendCaps($status);

    moveSpendLimits();

    expect(resolve(SpendCapSettings::class)->monthly_budget)->toBe(0.0)
        ->and(resolve(SettingsMigrator::class)->exists('ai-spend-caps.monthly_budget'))->toBeTrue()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/ai-spend-caps')->exists())->toBeFalse();
})->with([
    'turned off' => [ExtensionStatusEnum::Disabled],
    'no record' => [null],
]);

it('does nothing on a site that never had AI Spend Caps', function (): void {
    $before = resolve(AIOrchestratorSettings::class)->prompts;

    moveSpendLimits();

    expect(resolve(AIOrchestratorSettings::class)->prompts)->toBe($before);
});
