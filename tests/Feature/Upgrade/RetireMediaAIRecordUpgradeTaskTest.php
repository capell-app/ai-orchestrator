<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Upgrade\RetireMediaAIRecordUpgradeTask;
use Capell\Core\Data\UpgradeContext;
use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Models\CapellExtension;
use Capell\MediaAI\Actions\ResolveMediaAIEnabledAction;

beforeEach(function (): void {
    test()->registerAndMigrateSettings(
        ['2026_05_10_190871_01_create_ai-orchestrator_settings'],
        dirname(__DIR__, 3) . '/database/settings',
    );
});

function recordFormerMediaAI(ExtensionStatusEnum $status): void
{
    CapellExtension::query()->create(['composer_name' => 'capell-app/media-ai', 'name' => 'Media AI', 'status' => $status, 'installed_at' => now()]);
}

function runRetireMediaAITask(): bool
{
    $ran = resolve(RetireMediaAIRecordUpgradeTask::class)->run(new UpgradeContext(composerVersions: [], ledgerVersions: [], appliedStepIds: []));
    app()->forgetInstance(AIOrchestratorSettings::class);

    return $ran;
}

it('is run by capell:upgrade', function (): void {
    $tasks = array_map(static fn (object $task): string => $task::class, iterator_to_array(app()->tagged('capell.upgrade-tasks')));

    expect($tasks)->toContain(RetireMediaAIRecordUpgradeTask::class)
        ->and(resolve(RetireMediaAIRecordUpgradeTask::class)->label())->not->toContain('::');
});

it('clears the old Media AI record and keeps image editing on for a site that used it', function (): void {
    recordFormerMediaAI(ExtensionStatusEnum::Enabled);
    CapellExtension::query()->create(['composer_name' => 'capell-app/unrelated', 'name' => 'Unrelated', 'status' => ExtensionStatusEnum::Enabled, 'installed_at' => now()]);

    expect(runRetireMediaAITask())->toBeTrue()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/media-ai')->exists())->toBeFalse()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/unrelated')->exists())->toBeTrue()
        ->and(ResolveMediaAIEnabledAction::run())->toBeTrue();
});

it('keeps image editing off for a site that had turned Media AI off', function (ExtensionStatusEnum $status): void {
    recordFormerMediaAI($status);

    expect(runRetireMediaAITask())->toBeTrue()
        ->and(CapellExtension::query()->where('composer_name', 'capell-app/media-ai')->exists())->toBeFalse()
        ->and(resolve(AIOrchestratorSettings::class)->prompts['media_ai'] ?? null)->toBeFalse()
        ->and(ResolveMediaAIEnabledAction::run())->toBeFalse();
})->with([ExtensionStatusEnum::Disabled, ExtensionStatusEnum::Failed]);

it('keeps a switch someone has already saved', function (): void {
    recordFormerMediaAI(ExtensionStatusEnum::Disabled);
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->prompts = [...$settings->prompts, 'media_ai' => true];
    $settings->save();

    expect(runRetireMediaAITask())->toBeTrue()
        ->and(resolve(AIOrchestratorSettings::class)->prompts['media_ai'])->toBeTrue();
});

it('changes nothing on a site that never had Media AI', function (): void {
    $before = resolve(AIOrchestratorSettings::class)->prompts;

    expect(runRetireMediaAITask())->toBeTrue()
        ->and(resolve(AIOrchestratorSettings::class)->prompts)->toEqual($before)
        ->and(ResolveMediaAIEnabledAction::run())->toBeTrue();
});

it('covers every package that Composer replaces, with AI Spend Caps left to its settings migration', function (): void {
    $composer = capell_json_file_array(dirname(__DIR__, 3) . '/composer.json');
    $replaced = data_get($composer, 'replace');
    assert(is_array($replaced));

    expect([...RetireMediaAIRecordUpgradeTask::FORMER_PACKAGES, 'capell-app/ai-spend-caps'])->toEqualCanonicalizing(array_keys($replaced));
});
