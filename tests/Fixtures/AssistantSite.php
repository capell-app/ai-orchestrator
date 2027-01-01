<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Tests\Fixtures;

use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\Core\Models\Site;
use Capell\Tests\Fixtures\Models\User;
use Filament\Facades\Filament;
use Illuminate\Support\Facades\Cache;
use Prism\Prism\Prism;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;

/** A site with Capell's admin and roles for each site, as the assistant finds it. */
final class AssistantSite
{
    public const string KEY = 'sk-ant-not-a-real-key-7731';

    public static function open(): void
    {
        Cache::flush();
        config(['permission.teams' => true, 'prism.providers.anthropic.api_key' => '', 'prism.providers.openai.api_key' => '', 'prism.providers.gemini.api_key' => '']);
        resolve(PermissionRegistrar::class)->teams = true;
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();

        app()->instance('prism', new Prism);
        Filament::setCurrentPanel(Filament::getPanel('admin'));
        Filament::bootCurrentPanel();
        Filament::setServingStatus();
    }

    public static function close(): void
    {
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);
        resolve(PermissionRegistrar::class)->teams = false;
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        config(['permission.teams' => false]);
    }

    /** @param array<string, string|bool|int> $prompts */
    public static function connect(string $service = 'anthropic', string $key = self::KEY, float $monthlyLimit = 10, array $prompts = []): void
    {
        $settings = resolve(AIOrchestratorSettings::class);
        $settings->ai_provider = $service;
        $settings->ai_api_key = $key;
        $settings->ai_model = '';
        $settings->prompts = [...$settings->prompts, 'model' => '', 'spend_monthly_budget' => $monthlyLimit, ...$prompts];
        $settings->save();
        self::nextRequest();
    }

    /** What is worked out once for each request is worked out again. */
    public static function nextRequest(): void
    {
        app()->forgetInstance(AIOrchestratorSettings::class);
        app()->forgetInstance(AIOrchestratorRuntimeSettingsData::class);
        app()->forgetScopedInstances();
    }

    /** @param list<string> $rights */
    public static function person(Site $site, array $rights): User
    {
        $person = User::factory()->createOne();
        self::give($person, $site, $rights);
        session()->put('capell.current_site_id', $site->getKey());

        return $person;
    }

    /** @param list<string> $rights */
    public static function give(User $person, Site $site, array $rights): void
    {
        resolve(PermissionRegistrar::class)->setPermissionsTeamId(null);

        foreach ($rights as $right) {
            Permission::findOrCreate($right, 'web');
        }

        $role = Role::findOrCreate('assistant-' . hash('crc32b', implode('', $rights)), 'web');
        $role->syncPermissions($rights);

        $person->assignRoleForSite($site, $role->name);
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();
        resolve(PermissionRegistrar::class)->setPermissionsTeamId($site->id);
    }
}
