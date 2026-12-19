<?php

declare(strict_types=1);

namespace Capell\MediaAI\Actions;

use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use Throwable;

/**
 * Whether image editing is switched on: the Media AI switch on the AI settings
 * screen, unless a developer has turned the feature off in config. The saved
 * switch defaults to on, so an install that used Media AI before it joined AI
 * Orchestrator keeps working, and a site with no image service stays quiet.
 */
final class ResolveMediaAIEnabledAction
{
    use AsFake;
    use AsObject;

    public function handle(?AIOrchestratorSettings $settings = null): bool
    {
        if (config('capell-media-ai.enabled', true) !== true) {
            return false;
        }

        try {
            $settings ??= resolve(AIOrchestratorSettings::class);

            return ($settings->prompts['media_ai'] ?? true) !== false;
        } catch (Throwable) {
            // Settings are not migrated yet, for example during install or a fresh deploy.
            return true;
        }
    }
}
