<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Filament\Settings\AIOrchestratorSettingsSchema;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\MediaAI\Actions\ResolveMediaAIEnabledAction;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component as LivewireComponent;

beforeEach(function (): void {
    test()->registerAndMigrateSettings(
        ['2026_05_10_190871_01_create_ai-orchestrator_settings'],
        dirname(__DIR__, 3) . '/database/settings',
    );
});

/**
 * Fills the AI settings form from the saved settings, as the extension settings screen does.
 */
function mediaAISettingsForm(): Schema
{
    $livewire = new class extends LivewireComponent implements HasSchemas
    {
        use InteractsWithSchemas;

        /** @var array<string, mixed>|null */
        public ?array $data = [];
    };
    $schema = Schema::make($livewire)->statePath('data');
    $schema->components(array_values(array_filter(
        AIOrchestratorSettingsSchema::make($schema),
        static fn (mixed $component): bool => $component instanceof Component,
    )));
    $values = resolve(AIOrchestratorSettings::class)->toArray();
    // The browser sends text inputs as strings.
    $prompts = is_array($values['prompts'] ?? null) ? $values['prompts'] : [];
    $rate = $prompts['rate_limiting_requests_per_minute'] ?? null;
    $prompts['rate_limiting_requests_per_minute'] = is_scalar($rate) ? (string) $rate : null;
    $values['prompts'] = $prompts;
    $schema->fill($values);

    return $schema;
}

it('shows the Media AI box ticked on a fresh install and keeps it on when the screen is saved', function (): void {
    $settings = resolve(AIOrchestratorSettings::class);
    expect($settings->prompts)->not->toHaveKey('media_ai');

    $form = mediaAISettingsForm();

    expect(data_get($form->getRawState(), 'prompts.media_ai'))->toBeTrue();

    $settings->fill($form->getState());
    $settings->save();

    $saved = resolve(AIOrchestratorSettings::class);
    expect($saved->prompts['media_ai'])->toBeTrue()
        ->and(ResolveMediaAIEnabledAction::run())->toBeTrue();
});

it('shows the Media AI box unticked once it has been switched off', function (): void {
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->prompts = [...$settings->prompts, 'media_ai' => false];
    $settings->save();

    expect(data_get(mediaAISettingsForm()->getRawState(), 'prompts.media_ai'))->toBeFalse()
        ->and(ResolveMediaAIEnabledAction::run())->toBeFalse();
});
