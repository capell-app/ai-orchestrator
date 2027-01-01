<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions;

use Capell\Admin\Actions\SaveSettingsAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Enums\AiService;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\AiModels;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use SensitiveParameter;

/**
 * Saves the AI service of the site, and leaves the other AI settings as they are. An empty key keeps the saved one, but
 * only for the service it was saved for: a key never goes to another maker.
 *
 * @method static void run(AiService $service, string $key, string $model, float $monthlyLimit, bool $switchedOn)
 */
final class ConnectAiServiceAction
{
    use AsFake;
    use AsObject;

    /** @param string $model empty for the recommended one, whichever that is at the time */
    public function handle(AiService $service, #[SensitiveParameter] string $key, string $model, float $monthlyLimit, bool $switchedOn): void
    {
        $settings = resolve(AIOrchestratorSettings::class);
        $keepsKey = $key === '' && $service->needsKey() && AiModels::service($settings->ai_provider) === $service->value;

        SaveSettingsAction::run(AIOrchestratorSettings::class, [
            'ai_provider' => $service->value,
            'ai_api_key' => match (true) {
                $keepsKey => $settings->ai_api_key,
                $service->needsKey() => $key,
                default => '',
            },
            'ai_model' => $model,
            'prompts' => [
                ...$settings->prompts,
                'model' => $model,
                'spend_monthly_budget' => $monthlyLimit,
                'switched_on' => $switchedOn,
            ],
        ]);

        app()->forgetInstance(AIOrchestratorRuntimeSettingsData::class);
        app()->forgetInstance(PrismProvider::class);
    }
}
