<?php

declare(strict_types=1);

use Capell\Core\Enums\ExtensionStatusEnum;
use Capell\Core\Models\CapellExtension;
use Spatie\LaravelSettings\Migrations\SettingsMigration;

/**
 * AI Spend Caps is now part of AI Orchestrator, so its saved limits move to the AI settings screen.
 *
 * Limits on a site that had turned AI Spend Caps off are left where they are: moving them would start refusing AI
 * requests on a site that had chosen not to.
 */
return new class extends SettingsMigration
{
    private const array LIMITS = ['monthly_budget', 'per_user_daily_limit', 'hard_stop', 'warning_percent', 'warning_email'];

    public function up(): void
    {
        $extension = CapellExtension::query()->where('composer_name', 'capell-app/ai-spend-caps')->first();

        if ($extension?->status === ExtensionStatusEnum::Enabled && $this->migrator->exists('ai-orchestrator.prompts')) {
            $this->moveLimits();
        }

        $extension?->delete();
    }

    private function moveLimits(): void
    {
        $saved = [];

        foreach (self::LIMITS as $limit) {
            if (! $this->migrator->exists('ai-spend-caps.' . $limit)) {
                continue;
            }

            $this->migrator->update('ai-spend-caps.' . $limit, static function (mixed $value) use (&$saved, $limit): mixed {
                $saved['spend_' . $limit] = $value;

                return $value;
            });
        }

        // The settings store hands a saved map back as an object, so it is cast rather than checked for being an array.
        $this->migrator->update('ai-orchestrator.prompts', static fn (mixed $prompts): array => [...$saved, ...(array) $prompts]);

        foreach (self::LIMITS as $limit) {
            $this->migrator->deleteIfExists('ai-spend-caps.' . $limit);
        }
    }
};
