<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Providers;

use Capell\Admin\Contracts\Extenders\ResourceHeaderActionExtender;
use Capell\Admin\Data\Extensions\ExtensionManagementSurfaceData;
use Capell\Admin\Facades\CapellAdmin;
use Capell\AIOrchestrator\Actions\ResolveAIOrchestratorRuntimeSettingsAction;
use Capell\AIOrchestrator\Console\Commands\PruneAiGenerationPayloadsCommand;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Events\Ai\AiGenerationCompleted;
use Capell\AIOrchestrator\Events\Ai\AiGenerationFailed;
use Capell\AIOrchestrator\Filament\Settings\AIOrchestratorSettingsSchema;
use Capell\AIOrchestrator\Integrations\Authoring\AIAuthoringModule;
use Capell\AIOrchestrator\Listeners\Ai\LogAiGeneration;
use Capell\AIOrchestrator\Listeners\Ai\NotifyAiFailure;
use Capell\AIOrchestrator\Providers\Concerns\RegistersAdminAssistant;
use Capell\AIOrchestrator\Providers\Concerns\RegistersMediaAI;
use Capell\AIOrchestrator\Providers\Concerns\RegistersSpendCaps;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettingsRepository;
use Capell\AIOrchestrator\Support\Admin\AiAssistantPageResourceExtender;
use Capell\AIOrchestrator\Support\Ai\AIGenerationCache;
use Capell\AIOrchestrator\Support\Ai\AiRateLimiter;
use Capell\AIOrchestrator\Support\Ai\AiResponseParser;
use Capell\AIOrchestrator\Support\Ai\AiTokenCounter;
use Capell\AIOrchestrator\Support\Ai\Cache\RateLimitCache;
use Capell\AIOrchestrator\Support\Ai\Concerns\NormalizesAiValues;
use Capell\AIOrchestrator\Support\Ai\ManagedProviderCallRepository;
use Capell\AIOrchestrator\Support\Ai\PageQuestionPrompt;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\Ai\PromptRepository;
use Capell\AIOrchestrator\Support\AIOrchestratorModuleRegistry;
use Capell\AIOrchestrator\Support\AIOrchestratorPolicyGuardrailRegistry;
use Capell\AIOrchestrator\Upgrade\RetireMediaAIRecordUpgradeTask;
use Capell\Core\Support\Packages\AbstractPackageServiceProvider;
use Capell\MediaAI\Console\Commands\QueueImageDoctorBatchCommand;
use Capell\MediaAI\Console\Commands\RestoreImageDoctorMetadataCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Gate;
use Override;
use Spatie\LaravelPackageTools\Package;

final class AIOrchestratorServiceProvider extends AbstractPackageServiceProvider
{
    use NormalizesAiValues;
    use RegistersAdminAssistant;
    use RegistersMediaAI;
    use RegistersSpendCaps;

    public static string $name = 'capell-ai-orchestrator';

    public static string $packageName = 'capell-app/ai-orchestrator';

    /**
     * @return list<string>
     */
    public static function getSettingMigrations(): array
    {
        return [
            '2026_05_10_190871_01_create_ai-orchestrator_settings',
            '2026_09_04_213000_01_encrypt_ai_orchestrator_api_key',
            '2026_12_17_000001_01_move_spend_limits_into_ai_orchestrator_settings',
            '2026_12_29_000001_01_leave_ai_models_that_openai_switches_off',
        ];
    }

    #[Override]
    public function configurePackage(Package $package): void
    {
        $package
            ->name(self::$name)
            ->hasConfigFile([self::$name, 'capell-media-ai', 'capell-ai-spend-caps'])
            ->hasTranslations()
            ->hasViews(self::$name)
            ->hasCommand(PruneAiGenerationPayloadsCommand::class)
            ->hasCommand(QueueImageDoctorBatchCommand::class)
            ->hasCommand(RestoreImageDoctorMetadataCommand::class)
            ->hasMigrations([
                '2026_05_10_190870_02_create_ai_generation_histories_table',
                '2026_06_08_000001_add_cost_fields_to_ai_generation_histories_table',
                '2026_07_10_000001_add_site_id_to_ai_generation_histories_table',
                '2026_07_10_000002_create_ai_generation_requests_table',
                '2026_07_10_000003_encrypt_ai_generation_history_payloads',
                '2026_07_10_000003_encrypt_ai_generation_requests_table',
                '2026_07_20_000001_create_ai_managed_provider_calls_table',
                '2026_11_11_000002_index_ai_generation_histories_for_spend',
            ]);
    }

    #[Override]
    public function registeringPackage(): void
    {
        parent::registeringPackage();

        $this
            ->registerBindings()
            ->registerAiEngineBindings();

        $this->registerMediaAIBindings();
        $this->registerSpendCapBindings();

        // Registered before AI Orchestrator boots its installed runtime, because capell:upgrade runs it on every site.
        $this->app->tag([RetireMediaAIRecordUpgradeTask::class], RetireMediaAIRecordUpgradeTask::TAG);
    }

    public function registerSettingsRepository(): void
    {
        config()->set('settings.repositories.ai-orchestrator', [
            ...(array) config('settings.repositories.database'),
            'type' => AIOrchestratorSettingsRepository::class,
        ]);
    }

    #[Override]
    protected function bootInstalledRuntime(): void
    {
        $this->app->tag([AiAssistantPageResourceExtender::class], ResourceHeaderActionExtender::TAG);
        $this->bootMediaAI();
        $this->bootSpendCaps();
        Gate::define(AIAuthoringModule::WRITE_ABILITY, AIAuthoringModule::allowsWriting(...));

        $this->bootAdminAssistant();

        $this
            ->registerServices()
            ->registerAiEventListeners()
            ->registerSettingsSchema()
            ->registerPayloadPruningSchedule();
    }

    private function registerBindings(): self
    {
        $this->app->singleton(AIOrchestratorModuleRegistry::class);
        $this->app->singleton(AIOrchestratorPolicyGuardrailRegistry::class);
        $this->app->singleton(ManagedProviderCallRepository::class);

        // Deferred to booting: during registration spatie/laravel-settings may
        // not have merged its defaults yet, and a nested config()->set() here
        // would create `settings` holding only this repository. mergeConfigFrom
        // merges top-level keys only, so the `database` repository would then be
        // lost for that boot (it broke `artisan config:cache` in production).
        $this->app->booting(function (): void {
            $this->registerSettingsRepository();
        });

        return $this;
    }

    private function registerAiEngineBindings(): self
    {
        // Scoped, so a worker that keeps running reads the settings again for each job: a key that was removed is not used.
        $this->app->scoped(AIOrchestratorRuntimeSettingsData::class, fn (): AIOrchestratorRuntimeSettingsData => ResolveAIOrchestratorRuntimeSettingsAction::run());
        $this->app->scoped(PrismProvider::class, fn (Application $app): PrismProvider => new PrismProvider(
            $app->make(AIOrchestratorRuntimeSettingsData::class)->provider,
            $app->make(AIGenerationCache::class),
            $app->make(ManagedProviderCallRepository::class),
        ));

        $this->app->scoped(PromptRepository::class, fn (Application $app): PromptRepository => new PromptRepository($app->make(AIOrchestratorRuntimeSettingsData::class)->prompts, $app->make(AIOrchestratorRuntimeSettingsData::class)->brandVoice));

        $this->app->scoped(PageQuestionPrompt::class, fn (Application $app): PageQuestionPrompt => new PageQuestionPrompt($app->make(AIOrchestratorRuntimeSettingsData::class)->brandVoice));

        $this->app->singleton(AiResponseParser::class, fn (): AiResponseParser => new AiResponseParser);

        $this->app->scoped(AiRateLimiter::class, fn (Application $app): AiRateLimiter => new AiRateLimiter(
            $app->make(RateLimitCache::class),
            $app->make(AIOrchestratorRuntimeSettingsData::class)->rateLimiting,
        ));

        $this->app->singleton(AiTokenCounter::class, fn (): AiTokenCounter => new AiTokenCounter);

        $this->app->singleton(AIGenerationCache::class, fn (Application $app): AIGenerationCache => new AIGenerationCache(
            $this->aiString(config('cache.default')),
            $this->aiInt(config('capell-ai-orchestrator.cache.ttl', 600)),
        ));

        $this->app->singleton(RateLimitCache::class, fn (Application $app): RateLimitCache => new RateLimitCache($this->aiString(config('cache.default'))));

        return $this;
    }

    private function registerAiEventListeners(): self
    {
        $events = $this->app->make(Dispatcher::class);
        $events->listen(
            AiGenerationFailed::class,
            NotifyAiFailure::class,
        );
        $events->listen(
            AiGenerationCompleted::class,
            LogAiGeneration::class,
        );

        return $this;
    }

    private function registerSettingsSchema(): self
    {
        $this->surface()->settingsSchema('ai-orchestrator', AIOrchestratorSettingsSchema::class);
        $this->surface()->settingsClass('ai-orchestrator', AIOrchestratorSettings::class);

        // Without this the settings have no screen: Core's Settings page shows its own groups only.
        CapellAdmin::registerExtensionManagementSurface(ExtensionManagementSurfaceData::settings(
            packageName: self::$packageName,
            label: 'capell-ai-orchestrator::package.settings_surface',
            settingsGroup: AIOrchestratorSettings::group(),
            icon: 'heroicon-o-sparkles',
        ));

        return $this;
    }

    private function registerPayloadPruningSchedule(): self
    {
        $this->registerSchedule(static function (Schedule $schedule): void {
            $schedule->command('capell:ai-orchestrator:prune-generation-payloads')
                ->daily()
                ->withoutOverlapping()
                ->onOneServer();
        });

        return $this;
    }

    private function registerServices(): self
    {
        $this->callAfterResolving(
            AIOrchestratorModuleRegistry::class,
            function (AIOrchestratorModuleRegistry $registry): void {
                $this->registerOrchestratorModules($registry);
            },
        );

        return $this;
    }

    private function registerOrchestratorModules(AIOrchestratorModuleRegistry $registry): void
    {
        $this->registerAuthoringModule($registry);
    }

    private function registerAuthoringModule(AIOrchestratorModuleRegistry $registry): void
    {
        $registry->register(new AIAuthoringModule);
    }
}
