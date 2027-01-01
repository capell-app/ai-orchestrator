<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Health;

use Capell\AIOrchestrator\Actions\ResolveAIOrchestratorRuntimeSettingsAction;
use Capell\AIOrchestrator\Contracts\AIOrchestratorModule;
use Capell\AIOrchestrator\Data\AIOrchestratorCapabilityData;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Enums\AIOrchestratorApprovalLevel;
use Capell\AIOrchestrator\Enums\AiProviderProblem;
use Capell\AIOrchestrator\Integrations\Authoring\Capabilities\SuggestTitleCapabilityAction;
use Capell\AIOrchestrator\Providers\AIOrchestratorServiceProvider;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Support\Ai\AiModels;
use Capell\AIOrchestrator\Support\Ai\AiProviderConfiguration;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Support\AIOrchestratorModuleRegistry;
use Capell\Core\Contracts\Extensions\ChecksExtensionHealth;
use Capell\Core\Data\Diagnostics\DoctorCheckResultData;
use Capell\Core\Enums\Diagnostics\DoctorCheckSeverity;
use Capell\Core\Facades\CapellCore;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Translation\Translator;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use Throwable;

final class AiOrchestratorHealthCheck implements ChecksExtensionHealth
{
    /** How long before its end a model is named. */
    private const int DAYS_AHEAD = 60;

    public static function compatibleCapellApiVersion(): string
    {
        return '^1.0';
    }

    /**
     * @return Collection<int, DoctorCheckResultData>
     */
    public static function runDiagnostics(): Collection
    {
        $check = new self;

        return collect([
            $check->packageInstalledCheck(),
            $check->registryBindingCheck(),
            $check->moduleRegistryCheck(),
            $check->duplicateCapabilityProtectionCheck(),
            $check->runnableCapabilityActionsCheck(),
            $check->providerConfigurationCheck(),
            $check->modelsCheck(),
        ]);
    }

    public static function passed(): bool
    {
        return self::runDiagnostics()
            ->every(static fn (DoctorCheckResultData $result): bool => $result->passed);
    }

    public function providerConfigurationCheck(): DoctorCheckResultData
    {
        $problems = new AiProviderConfiguration(resolve(AIOrchestratorRuntimeSettingsData::class))->problems();
        $passed = $problems === [];

        return new DoctorCheckResultData(
            label: $this->translate('capell-ai-orchestrator::package.health_provider_configuration_label'),
            passed: $passed,
            message: $passed
                ? $this->translate('capell-ai-orchestrator::package.health_provider_configuration_passed')
                : implode(' ', array_map(static fn (AiProviderProblem $problem): string => $problem->message(), $problems)),
            remediation: $passed ? null : $this->translate('capell-ai-orchestrator::package.health_provider_configuration_remediation'),
            id: 'ai.orchestrator.provider_configuration',
        );
    }

    /** A model that its maker has switched off or will soon, named where no migration can change it, such as the .env file. */
    public function modelsCheck(): DoctorCheckResultData
    {
        $endings = [];

        foreach (AiConnection::connected() ? $this->modelsInUse() : [] as $place => $model) {
            $day = AiModels::switchedOffOn($model);

            if ($day instanceof CarbonImmutable && $day->lessThanOrEqualTo(CarbonImmutable::now()->addDays(self::DAYS_AHEAD))) {
                $words = ['model' => $model, 'place' => $place, 'date' => $day->isoFormat('LL')];
                $endings[] = $day->isPast()
                    ? $this->translate('capell-ai-orchestrator::package.health_models_ended', $words)
                    : $this->translate('capell-ai-orchestrator::package.health_models_ending', $words);
            }
        }

        return new DoctorCheckResultData(
            label: $this->translate('capell-ai-orchestrator::package.health_models_label'),
            passed: $endings === [],
            message: $endings === [] ? $this->translate('capell-ai-orchestrator::package.health_models_passed') : implode(' ', $endings),
            remediation: $endings === [] ? null : $this->translate('capell-ai-orchestrator::package.health_models_remediation'),
            id: 'ai.orchestrator.models',
            severity: DoctorCheckSeverity::Warning,
        );
    }

    public function packageInstalledCheck(): DoctorCheckResultData
    {
        $installed = CapellCore::isPackageInstalled(AIOrchestratorServiceProvider::$packageName);

        return new DoctorCheckResultData(
            label: $this->translate('capell-ai-orchestrator::package.health_package_installed_label'),
            passed: $installed,
            message: $installed
                ? $this->translate('capell-ai-orchestrator::package.health_package_installed_passed')
                : $this->translate('capell-ai-orchestrator::package.health_package_installed_failed'),
            remediation: $installed
                ? null
                : $this->translate('capell-ai-orchestrator::package.health_package_installed_remediation'),
            id: 'legacy.ai.orchestrator.installation',
        );
    }

    public function registryBindingCheck(): DoctorCheckResultData
    {
        $bound = $this->registryBindingIsHealthy();

        return new DoctorCheckResultData(
            label: $this->translate('capell-ai-orchestrator::package.health_registry_binding_label'),
            passed: $bound,
            message: $bound
                ? $this->translate('capell-ai-orchestrator::package.health_registry_binding_passed')
                : $this->translate('capell-ai-orchestrator::package.health_registry_binding_failed'),
            remediation: $bound
                ? null
                : $this->translate('capell-ai-orchestrator::package.health_registry_binding_remediation'),
            id: 'legacy.ai.orchestrator.registry.binding',
        );
    }

    public function moduleRegistryCheck(): DoctorCheckResultData
    {
        $moduleCount = $this->moduleCount();

        return new DoctorCheckResultData(
            label: $this->translate('capell-ai-orchestrator::package.health_module_registry_label'),
            passed: $moduleCount > 0,
            message: $moduleCount > 0
                ? $this->translate('capell-ai-orchestrator::package.health_module_registry_passed', ['count' => (string) $moduleCount])
                : $this->translate('capell-ai-orchestrator::package.health_module_registry_failed'),
            remediation: $moduleCount > 0
                ? null
                : $this->translate('capell-ai-orchestrator::package.health_module_registry_remediation'),
            id: 'legacy.ai.orchestrator.registered.modules',
        );
    }

    public function duplicateCapabilityProtectionCheck(): DoctorCheckResultData
    {
        $protected = $this->duplicateCapabilityProtectionIsHealthy();

        return new DoctorCheckResultData(
            label: $this->translate('capell-ai-orchestrator::package.health_duplicate_capability_label'),
            passed: $protected,
            message: $protected
                ? $this->translate('capell-ai-orchestrator::package.health_duplicate_capability_passed')
                : $this->translate('capell-ai-orchestrator::package.health_duplicate_capability_failed'),
            remediation: $protected
                ? null
                : $this->translate('capell-ai-orchestrator::package.health_duplicate_capability_remediation'),
            id: 'legacy.ai.orchestrator.duplicate.capability.protection',
        );
    }

    public function runnableCapabilityActionsCheck(): DoctorCheckResultData
    {
        $notRunnableCapabilities = $this->notRunnableCapabilities();

        return new DoctorCheckResultData(
            label: $this->translate('capell-ai-orchestrator::package.health_runnable_actions_label'),
            passed: $notRunnableCapabilities === [],
            message: $notRunnableCapabilities === []
                ? $this->translate('capell-ai-orchestrator::package.health_runnable_actions_passed')
                : $this->translate('capell-ai-orchestrator::package.health_runnable_actions_failed', ['capabilities' => implode(', ', $notRunnableCapabilities)]),
            remediation: $notRunnableCapabilities === []
                ? null
                : $this->translate('capell-ai-orchestrator::package.health_runnable_actions_remediation'),
            id: 'legacy.ai.orchestrator.runnable.actions',
        );
    }

    public function registryBindingIsHealthy(): bool
    {
        if (! app()->bound(AIOrchestratorModuleRegistry::class)) {
            return false;
        }

        try {
            return app()->make(AIOrchestratorModuleRegistry::class) instanceof AIOrchestratorModuleRegistry;
        } catch (Throwable) {
            return false;
        }
    }

    public function moduleCount(): int
    {
        try {
            return count(app()->make(AIOrchestratorModuleRegistry::class)->modules());
        } catch (Throwable) {
            return 0;
        }
    }

    public function duplicateCapabilityProtectionIsHealthy(): bool
    {
        try {
            (new AIOrchestratorModuleRegistry)->register(new class implements AIOrchestratorModule
            {
                public function key(): string
                {
                    return 'duplicate-capability-health';
                }

                public function label(): string
                {
                    return 'Duplicate capability health';
                }

                /**
                 * @return array<int, AIOrchestratorCapabilityData>
                 */
                public function capabilities(): array
                {
                    return [
                        new AIOrchestratorCapabilityData(
                            key: 'duplicate',
                            label: 'Duplicate',
                            description: 'First duplicate capability.',
                            actionClass: SuggestTitleCapabilityAction::class,
                            approvalLevel: AIOrchestratorApprovalLevel::Draft,
                        ),
                        new AIOrchestratorCapabilityData(
                            key: 'duplicate',
                            label: 'Duplicate',
                            description: 'Second duplicate capability.',
                            actionClass: SuggestTitleCapabilityAction::class,
                            approvalLevel: AIOrchestratorApprovalLevel::Draft,
                        ),
                    ];
                }
            });
        } catch (InvalidArgumentException) {
            return true;
        } catch (Throwable) {
            return false;
        }

        return false;
    }

    /**
     * @return list<string>
     */
    public function notRunnableCapabilities(): array
    {
        try {
            $registry = app()->make(AIOrchestratorModuleRegistry::class);
        } catch (Throwable) {
            return [
                $this->translate('capell-ai-orchestrator::package.health_runnable_actions_registry_missing'),
            ];
        }

        if (! $registry instanceof AIOrchestratorModuleRegistry) {
            return [
                $this->translate('capell-ai-orchestrator::package.health_runnable_actions_registry_missing'),
            ];
        }

        $notRunnableCapabilities = [];

        foreach ($registry->modules() as $module) {
            foreach ($module->capabilities() as $capability) {
                if (class_exists($capability->actionClass) && method_exists($capability->actionClass, 'run')) {
                    continue;
                }

                $notRunnableCapabilities[] = sprintf('%s:%s', $module->key(), $capability->key);
            }
        }

        return $notRunnableCapabilities;
    }

    /** @return array<string, string> The models that requests go to, by the place where each is set. */
    private function modelsInUse(): array
    {
        $prism = resolve(PrismProvider::class);
        $saved = rescue(static fn (): mixed => resolve(AIOrchestratorSettings::class)->prompts['model'] ?? null, report: false);
        $allowed = (array) (ResolveAIOrchestratorRuntimeSettingsAction::run()->provider['allowed_models'] ?? []);
        $models = [
            match (true) {
                $saved === $prism->model() => $this->translate('capell-ai-orchestrator::package.health_models_place_screen'),
                in_array($prism->model(), $allowed, true) => $this->translate('capell-ai-orchestrator::package.health_models_place_allowed'),
                default => $this->translate('capell-ai-orchestrator::package.health_models_place_server'),
            } => $prism->model(),
        ];
        $features = config('capell-ai-orchestrator.features');

        foreach (is_array($features) ? $features : [] as $feature => $settings) {
            if (is_array($settings) && filled($settings['model'] ?? null)) {
                $models[$this->translate('capell-ai-orchestrator::package.health_models_place_feature', ['feature' => (string) $feature])] = $prism->model($settings['model']);
            }
        }

        $translations = config('capell-translation-manager.ai.model');

        if (filled($translations)) {
            $models[$this->translate('capell-ai-orchestrator::package.health_models_place_translations')] = $prism->model($translations);
        }

        $pictures = config('capell-ai-orchestrator.prism.image_model');

        if (is_string($pictures) && $pictures !== '') {
            $models[$this->translate('capell-ai-orchestrator::package.health_models_place_pictures')] = $pictures;
        }

        return $models;
    }

    /**
     * @param  array<string, string>  $replace
     */
    private function translate(string $key, array $replace = []): string
    {
        $translation = resolve(Translator::class)->get($key, $replace);

        return is_string($translation) ? $translation : $key;
    }
}
