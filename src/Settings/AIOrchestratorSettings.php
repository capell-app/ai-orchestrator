<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Settings;

use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Core\Contracts\SettingsContract;
use Override;
use Spatie\LaravelSettings\Settings;

class AIOrchestratorSettings extends Settings implements SettingsContract
{
    public bool $page_content_generator;

    public bool $page_title_suggestions;

    public bool $ai_creator;

    public string $ai_provider;

    public string $ai_model;

    public string $ai_api_key;

    public string $image_provider;

    public string $image_model;

    public string $image_default_size;

    /** @phpstan-var array<string, bool|int|float|string|list<string>|array<string, string|int|float>> */
    public array $prompts;

    public static function group(): string
    {
        return 'ai-orchestrator';
    }

    /**
     * Core lists every installed package's settings class, including in a boot that never loads this package's
     * provider, which is the only thing that registers the repository. Without it the class uses the default one.
     */
    public static function repository(): ?string
    {
        return config()->has('settings.repositories.ai-orchestrator') ? 'ai-orchestrator' : null;
    }

    /** @return list<string> */
    #[Override]
    public static function encrypted(): array
    {
        return ['ai_api_key'];
    }

    /**
     * The settings screen fills its form from this array. A switch for AI or Media AI that nobody has saved reads as on, as
     * it does at runtime, so the box starts ticked and saving the screen keeps it on. Spend limits nobody has saved show their
     * defaults for the same reason.
     *
     * @return array<string, mixed>
     */
    #[Override]
    public function toArray(): array
    {
        $values = parent::toArray();
        $prompts = is_array($values['prompts'] ?? null) ? $values['prompts'] : [];
        $prompts['media_ai'] ??= true;
        $prompts['switched_on'] ??= true;
        $values['prompts'] = [...SpendCapSettings::DEFAULTS, ...$prompts];

        return $values;
    }
}
