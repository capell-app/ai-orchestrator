<?php

declare(strict_types=1);

use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * OpenAI switches gpt-4o and gpt-4o-mini off on 14 January 2027. Sites have gpt-4o saved because an earlier migration
 * put it there. An empty model means the recommended one of the service that the site uses, and no other name is touched.
 */
return new class extends SettingsMigration
{
    private const array SWITCHED_OFF = ['gpt-4o', 'gpt-4o-mini'];

    /** Off since 12 May 2026. */
    private const array SWITCHED_OFF_FOR_PICTURES = ['dall-e-3', 'dall-e-2'];

    public function up(): void
    {
        if ($this->migrator->exists('ai-orchestrator.ai_model')) {
            $this->migrator->update('ai-orchestrator.ai_model', static fn (mixed $model): mixed => in_array($model, self::SWITCHED_OFF, true) ? '' : $model);
        }

        if ($this->migrator->exists('ai-orchestrator.image_model')) {
            $this->migrator->update('ai-orchestrator.image_model', static fn (mixed $model): mixed => in_array($model, self::SWITCHED_OFF_FOR_PICTURES, true) ? '' : $model);
        }

        if ($this->migrator->exists('ai-orchestrator.prompts')) {
            // The settings store hands a saved map back as an object, so it is cast rather than checked for being an array.
            $this->migrator->update('ai-orchestrator.prompts', static function (mixed $prompts): array {
                $prompts = (array) $prompts;

                if (in_array($prompts['model'] ?? null, self::SWITCHED_OFF, true)) {
                    unset($prompts['model']);
                }

                return $prompts;
            });
        }
    }
};
