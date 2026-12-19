<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Providers\Concerns;

use Capell\Admin\Contracts\Extenders\MediaEditActionExtender;
use Capell\Admin\Support\MediaScope;
use Capell\AIOrchestrator\Data\AIOrchestratorRunData;
use Capell\AIOrchestrator\Support\AIOrchestratorModuleRegistry;
use Capell\Core\Models\Media;
use Capell\MediaAI\Actions\ResolveMediaAIEnabledAction;
use Capell\MediaAI\Actions\RunImageEditingCapabilityAction;
use Capell\MediaAI\Contracts\ImageDoctor;
use Capell\MediaAI\Contracts\ImageEditingProvider;
use Capell\MediaAI\Contracts\WebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Contracts\WebsiteMediaAssetRepository;
use Capell\MediaAI\Contracts\WebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Data\WebsiteMediaLicencePolicyData;
use Capell\MediaAI\Data\WebsiteMediaSigningKeyData;
use Capell\MediaAI\Filament\MediaAIEditActionExtender;
use Capell\MediaAI\Support\AIOrchestratorImageDoctor;
use Capell\MediaAI\Support\FilesystemWebsiteMediaAssetRepository;
use Capell\MediaAI\Support\HttpImageEditingProvider;
use Capell\MediaAI\Support\HttpWebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Support\KeyringWebsiteMediaProviderAttestationVerifier;
use Capell\MediaAI\Support\MediaAIImageEditingModule;
use Capell\MediaAI\Support\NullImageDoctor;
use Capell\MediaAI\Support\UnavailableImageEditingProvider;
use Capell\MediaAI\Support\UnavailableWebsiteMediaAcquisitionProvider;
use Capell\MediaAI\Support\UnavailableWebsiteMediaAssetRepository;
use DateTimeImmutable;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Filesystem\FilesystemManager;
use Illuminate\Support\Facades\Gate;
use Throwable;

trait RegistersMediaAI
{
    /** Binds Media AI's contracts and adds its Doctor image action to the media edit page. */
    protected function registerMediaAIBindings(): void
    {
        $this->app->singletonIf(ImageDoctor::class, fn (): ImageDoctor => $this->imageDoctor());
        $this->app->singletonIf(ImageEditingProvider::class, fn (): ImageEditingProvider => $this->imageEditingProvider());
        $this->app->singletonIf(WebsiteMediaAcquisitionProvider::class, function (): WebsiteMediaAcquisitionProvider {
            if (config('capell-media-ai.website_generator.provider.driver') !== 'http') {
                return new UnavailableWebsiteMediaAcquisitionProvider;
            }

            $provider = new HttpWebsiteMediaAcquisitionProvider(
                $this->nullableConfigurationString('website_generator.provider.endpoint'),
                $this->nullableConfigurationString('website_generator.provider.request_key_identity'),
                $this->nullableConfigurationString('website_generator.provider.request_secret'),
                $this->signingKeys('website_generator.provider.receipt_keys'),
                $this->nullableConfigurationString('website_generator.provider.release_version'),
                $this->nullableConfigurationString('website_generator.provider.release_reference'),
                $this->nullableConfigurationString('website_generator.provider.provider_identity'),
                $this->nullableConfigurationString('website_generator.provider.model_identity'),
                $this->nullableConfigurationString('website_generator.provider.licensing_policy_identity'),
                $this->nullableConfigurationString('website_generator.provider.licensing_policy_digest'),
                $this->licencePolicies('website_generator.provider.approved_licences'),
                $this->configurationInteger('website_generator.provider.timeout_seconds', 120),
                $this->configurationInteger('website_generator.provider.connect_timeout_seconds', 5),
                $this->configurationInteger('website_generator.provider.max_response_bytes', 40_000_000),
            );

            return $provider->available() ? $provider : new UnavailableWebsiteMediaAcquisitionProvider;
        });
        $this->app->singletonIf(WebsiteMediaAssetRepository::class, function (): WebsiteMediaAssetRepository {
            $disk = config('capell-media-ai.website_generator.repository.disk');
            $keyIdentity = config('capell-media-ai.website_generator.repository.active_signing_key_identity');
            $prefix = config('capell-media-ai.website_generator.repository.prefix', 'media-ai/website-generator');
            if (! is_string($disk) || ! is_string($keyIdentity)) {
                return new UnavailableWebsiteMediaAssetRepository;
            }

            return new FilesystemWebsiteMediaAssetRepository(
                $this->app->make(FilesystemManager::class),
                $disk,
                is_string($prefix) && $prefix !== '' ? $prefix : 'media-ai/website-generator',
                $keyIdentity,
                $this->signingKeys('website_generator.repository.signing_keys'),
            );
        });
        $this->app->singletonIf(WebsiteMediaProviderAttestationVerifier::class, fn (): WebsiteMediaProviderAttestationVerifier => new KeyringWebsiteMediaProviderAttestationVerifier(
            $this->signingKeys('website_generator.provider.receipt_keys'),
            (string) $this->nullableConfigurationString('website_generator.provider.provider_identity'),
            (string) $this->nullableConfigurationString('website_generator.provider.model_identity'),
            (string) $this->nullableConfigurationString('website_generator.provider.release_version'),
            (string) $this->nullableConfigurationString('website_generator.provider.release_reference'),
        ));

        if (
            config('capell-media-ai.enabled', true) === true
            && interface_exists(MediaEditActionExtender::class)
        ) {
            $this->app->tag(MediaAIEditActionExtender::class, MediaEditActionExtender::TAG);
        }
    }

    protected function bootMediaAI(): void
    {
        $this->registerDoctorImageAbility();
        $this->registerImageEditingModule();
    }

    /**
     * A user-initiated orchestrator run of Doctor image must be allowed to edit the
     * source media on its site. Media AI's own queued runs are authorised per site by
     * ResolveAuthorizedImageDoctorMediaAction before the provider is called.
     */
    private function registerDoctorImageAbility(): void
    {
        Gate::define(MediaAIImageEditingModule::DOCTOR_IMAGE_ABILITY, static function (mixed $user, mixed $run = null): bool {
            if (! $user instanceof Authenticatable || ! $run instanceof AIOrchestratorRunData) {
                return false;
            }

            $media = RunImageEditingCapabilityAction::media($run);

            return $media instanceof Media
                && MediaScope::actorCanUseMedia($user, $media)
                && Gate::forUser($user)->allows('update', $media);
        });
    }

    private function registerImageEditingModule(): void
    {
        $this->callAfterResolving(AIOrchestratorModuleRegistry::class, function (AIOrchestratorModuleRegistry $registry): void {
            $this->ensureImageEditingModule($registry);
        });
    }

    /** Registers Doctor image with AI Orchestrator only while a usable provider is configured. */
    private function ensureImageEditingModule(object $registry): void
    {
        if (
            ! $registry instanceof AIOrchestratorModuleRegistry
            || ! ResolveMediaAIEnabledAction::run()
            || isset($registry->modules()[$this->moduleKey()])
            || ! $this->app->make(ImageEditingProvider::class)->available()
        ) {
            return;
        }

        $registry->register(new MediaAIImageEditingModule($this->moduleKey(), $this->capabilityKey()));
    }

    private function imageEditingProvider(): ImageEditingProvider
    {
        if (config('capell-media-ai.image_doctor.provider.driver') !== 'http') {
            return new UnavailableImageEditingProvider;
        }

        $allowedHosts = config('capell-media-ai.image_doctor.provider.allowed_hosts', []);
        $allowedHosts = is_string($allowedHosts) ? explode(',', $allowedHosts) : (is_array($allowedHosts) ? $allowedHosts : []);

        $provider = new HttpImageEditingProvider(
            $this->nullableConfigurationString('image_doctor.provider.endpoint'),
            $this->nullableConfigurationString('image_doctor.provider.api_key'),
            array_values(array_filter(array_map(static fn (mixed $host): string => is_string($host) ? trim($host) : '', $allowedHosts))),
            $this->configurationInteger('image_doctor.provider.connect_timeout_seconds', 5),
            $this->configurationInteger('image_doctor.provider.timeout_seconds', 60),
            $this->configurationInteger('image_doctor.provider.max_request_bytes', 10_485_760),
            $this->configurationInteger('image_doctor.provider.max_response_bytes', 20_971_520),
        );

        return $provider->available() ? $provider : new UnavailableImageEditingProvider;
    }

    private function imageDoctor(): ImageDoctor
    {
        if (config('capell-media-ai.image_doctor.driver') !== 'ai_orchestrator' || ! ResolveMediaAIEnabledAction::run()) {
            return new NullImageDoctor;
        }

        $registryClass = AIOrchestratorModuleRegistry::class;

        try {
            $registry = $this->app->make($registryClass);

            if (! is_object($registry) || ! method_exists($registry, 'capability')) {
                return new NullImageDoctor((string) __('capell-ai-orchestrator::media-ai.ai_orchestrator_registry_unavailable'));
            }

            $this->ensureImageEditingModule($registry);
            $registry->capability($this->moduleKey(), $this->capabilityKey());
        } catch (Throwable) {
            return new NullImageDoctor((string) __('capell-ai-orchestrator::media-ai.ai_orchestrator_capability_unavailable', [
                'module' => $this->moduleKey(),
                'capability' => $this->capabilityKey(),
            ]));
        }

        return new AIOrchestratorImageDoctor;
    }

    private function moduleKey(): string
    {
        $moduleKey = config('capell-media-ai.image_doctor.ai_orchestrator.module', 'media-ai');

        return is_string($moduleKey) && $moduleKey !== '' ? $moduleKey : 'media-ai';
    }

    private function capabilityKey(): string
    {
        $capabilityKey = config('capell-media-ai.image_doctor.ai_orchestrator.capability', 'doctor-image');

        return is_string($capabilityKey) && $capabilityKey !== '' ? $capabilityKey : 'doctor-image';
    }

    private function nullableConfigurationString(string $key): ?string
    {
        $value = config('capell-media-ai.' . $key);

        return is_string($value) && trim($value) !== '' ? $value : null;
    }

    /** @return list<WebsiteMediaSigningKeyData> */
    private function signingKeys(string $key): array
    {
        $value = config('capell-media-ai.' . $key, []);
        if (! is_array($value)) {
            return [];
        }

        $keys = [];
        $identities = [];
        foreach ($value as $entry) {
            if (! is_array($entry) || ! is_string($entry['identity'] ?? null) || ! is_string($entry['secret'] ?? null) || ! is_string($entry['valid_from'] ?? null)) {
                return [];
            }

            try {
                if (isset($identities[$entry['identity']])) {
                    return [];
                }

                $identities[$entry['identity']] = true;
                $keys[] = new WebsiteMediaSigningKeyData($entry['identity'], $entry['secret'], ($entry['active'] ?? false) === true, ($entry['revoked'] ?? false) === true, new DateTimeImmutable($entry['valid_from']), is_string($entry['valid_until'] ?? null) ? new DateTimeImmutable($entry['valid_until']) : null);
            } catch (Throwable) {
                return [];
            }
        }

        return $keys;
    }

    /** @return list<WebsiteMediaLicencePolicyData> */
    private function licencePolicies(string $key): array
    {
        $value = config('capell-media-ai.' . $key, []);
        if (! is_array($value)) {
            return [];
        }

        $policies = [];
        $identities = [];
        foreach ($value as $entry) {
            if (! is_array($entry) || ! is_string($entry['identity'] ?? null) || ! is_string($entry['terms_digest'] ?? null) || ! is_string($entry['valid_from'] ?? null) || ! is_array($entry['jurisdictions'] ?? null)) {
                return [];
            }

            try {
                if (isset($identities[$entry['identity']])) {
                    return [];
                }

                $identities[$entry['identity']] = true;
                $jurisdictions = array_values(array_filter(
                    $entry['jurisdictions'],
                    is_string(...),
                ));
                if (count($jurisdictions) !== count($entry['jurisdictions'])) {
                    return [];
                }

                $policies[] = new WebsiteMediaLicencePolicyData($entry['identity'], $entry['terms_digest'], ($entry['active'] ?? false) === true, ($entry['revoked'] ?? false) === true, new DateTimeImmutable($entry['valid_from']), is_string($entry['valid_until'] ?? null) ? new DateTimeImmutable($entry['valid_until']) : null, ($entry['attribution_required'] ?? false) === true, $jurisdictions);
            } catch (Throwable) {
                return [];
            }
        }

        usort($policies, static fn (WebsiteMediaLicencePolicyData $left, WebsiteMediaLicencePolicyData $right): int => $left->identity <=> $right->identity);

        return $policies;
    }

    private function configurationInteger(string $key, int $default): int
    {
        $value = config('capell-media-ai.' . $key, $default);

        return is_int($value) ? $value : $default;
    }
}
