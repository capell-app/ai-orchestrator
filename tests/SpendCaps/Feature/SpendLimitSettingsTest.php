<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Filament\Settings\AIOrchestratorSettingsSchema;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\AiSpendCaps\Support\SpendCapChecker;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Component as LivewireComponent;

/**
 * The AI settings form, filled from the saved settings as the settings screen does.
 *
 * @param  array<string, mixed>  $typed  prompt values typed over the saved ones
 */
function spendLimitsForm(array $typed = []): Schema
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
    $prompts = is_array($values['prompts'] ?? null) ? $values['prompts'] : [];
    $rate = $prompts['rate_limiting_requests_per_minute'] ?? null;
    $values['prompts'] = [...$prompts, 'rate_limiting_requests_per_minute' => is_scalar($rate) ? (string) $rate : null];
    $schema->fill($values);

    // Set after filling, as typing does: filling would round a part percentage before it could be refused.
    foreach ($typed as $field => $value) {
        data_set($livewire, 'data.prompts.' . $field, $value);
    }

    return $schema;
}

it('starts with no limits and the hard stop on, and saving the screen keeps it that way', function (): void {
    $form = spendLimitsForm();

    expect(data_get($form->getRawState(), 'prompts.spend_hard_stop'))->toBeTrue()
        ->and(data_get($form->getRawState(), 'prompts.spend_warning_percent'))->toEqual(80);

    $settings = resolve(AIOrchestratorSettings::class);
    $settings->fill($form->getState());
    $settings->save();

    $limits = resolve(SpendCapSettings::class);

    expect($limits->monthly_budget)->toBe(0.0)
        ->and($limits->per_user_daily_limit)->toBe(0.0)
        ->and($limits->hard_stop)->toBeTrue()
        ->and($limits->warning_percent)->toBe(80)
        ->and($limits->warning_email)->toBe('');
});

it('applies the limits typed on the AI settings screen to the next request', function (): void {
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->fill(spendLimitsForm([
        'spend_monthly_budget' => '250',
        'spend_per_user_daily_limit' => '5.5',
        'spend_hard_stop' => false,
        'spend_warning_percent' => '60',
        'spend_warning_email' => 'owner@example.test',
    ])->getState());
    $settings->save();

    $limits = resolve(SpendCapSettings::class);

    expect($limits->monthly_budget)->toBe(250.0)
        ->and($limits->per_user_daily_limit)->toBe(5.5)
        ->and($limits->hard_stop)->toBeFalse()
        ->and($limits->warning_percent)->toBe(60)
        ->and($limits->warning_email)->toBe('owner@example.test');
});

it('refuses limits that make no sense', function (string $field, mixed $value): void {
    expect(fn (): array => spendLimitsForm([$field => $value])->getState())->toThrow(ValidationException::class);
})->with([
    'a negative budget' => ['spend_monthly_budget', '-1'],
    'a negative daily limit' => ['spend_per_user_daily_limit', '-1'],
    'a part percentage' => ['spend_warning_percent', '80.5'],
    'more than the whole budget' => ['spend_warning_percent', '101'],
    'an address that is not an email' => ['spend_warning_email', 'owner'],
]);

it('adds up no spending on a site that has set no limits', function (): void {
    resolve(SpendCapSettings::class);
    DB::enableQueryLog();

    expect((new SpendCapChecker)->providerCallDenial(1))->toBeNull()
        ->and(collect(DB::getQueryLog())->pluck('query')->filter(static fn (mixed $query): bool => is_string($query) && str_contains($query, 'ai_generation_histories'))->all())->toBe([]);
});

it('refuses a model that belongs to another service than the chosen one', function (): void {
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->ai_provider = 'anthropic';
    $settings->save();

    $refused = null;

    try {
        spendLimitsForm(['model' => 'gpt-6-luna'])->getState();
    } catch (ValidationException $validationException) {
        $refused = array_keys($validationException->errors());
    }

    expect($refused)->toBe(['data.prompts.model'])
        ->and(data_get(spendLimitsForm(['model' => 'claude-sonnet-5-6'])->getState(), 'prompts.model'))->toBe('claude-sonnet-5-6');
});
