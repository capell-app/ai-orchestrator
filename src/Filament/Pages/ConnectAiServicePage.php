<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Filament\Pages;

use BackedEnum;
use Capell\Admin\Actions\SaveSettingsAction;
use Capell\Admin\Enums\NavigationGroupEnum;
use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\AIOrchestrator\Actions\ConnectAiServiceAction;
use Capell\AIOrchestrator\Actions\TestAiServiceAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Data\AiServiceTestData;
use Capell\AIOrchestrator\Enums\AiService;
use Capell\AIOrchestrator\Filament\Concerns\HasAITabs;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Support\Ai\AiModels;
use Capell\AIOrchestrator\Support\Ai\AiQueue;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AiSpendCaps\Filament\Pages\AiUsagePage;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Core\Contracts\Permissions\UserAccess;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Support\Icons\Heroicon;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Override;
use SensitiveParameter;

/**
 * "Connect a service": which AI service the site uses, its key, the model and the monthly limit. The key is no property
 * of this page, because Livewire sends those back to the browser. It comes in with a click and is not repeated.
 */
final class ConnectAiServicePage extends Page
{
    use HasAITabs;

    public const string OTHER_MODEL = 'other';

    private const string TESTED = 'capell-ai-orchestrator.tested-service';

    private const int HIGHEST_LIMIT = 100_000;

    public string $service = AiService::Claude->value;

    /** Empty for the recommended one. */
    public string $model = '';

    public string $otherModel = '';

    public string $monthlyLimit = '';

    /** @var array{answered: bool, refused: bool, message: string}|null */
    #[Locked]
    public ?array $result = null;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedSparkles;

    protected static ?string $slug = 'ai-orchestrator/connect';

    /** Its own flag: the inherited one is shared, so another package hiding its page would hide this one too. */
    protected static bool $shouldRegisterNavigation = true;

    protected static ?int $navigationSort = 60;

    protected string $view = 'capell-ai-orchestrator::filament.pages.connect';

    /** Whoever may change the settings of extensions, the same as for the other AI settings. */
    #[Override]
    public static function canAccess(): bool
    {
        $user = auth()->user();

        return $user instanceof Authenticatable && parent::canAccess()
            && (resolve(UserAccess::class)->isGlobalAdministrator($user) || ExtensionsPage::canManageExtensions());
    }

    #[Override]
    public static function getNavigationLabel(): string
    {
        return (string) __('capell-ai-orchestrator::connect.navigation_label');
    }

    /** @return list<string> */
    #[Override]
    public static function getNavigationItemActiveRoutePattern(): array
    {
        return [self::getRouteName(), AiUsagePage::getRouteName(), AIOrchestratorCapabilityCatalogPage::getRouteName()];
    }

    /** Beside Extensions, so the Settings menu stays within its item limit. */
    #[Override]
    public static function getNavigationParentItem(): ?string
    {
        return ExtensionsPage::canAccess() ? ExtensionsPage::getNavigationLabel() : null;
    }

    #[Override]
    public static function getNavigationGroup(): NavigationGroupEnum
    {
        return NavigationGroupEnum::Settings;
    }

    /** @return array{section: string, about: string, words: string} how Capell's Settings screen lists this screen */
    public static function settingsScreen(): array
    {
        return ['section' => 'extensions', 'about' => (string) __('capell-ai-orchestrator::connect.about'), 'words' => (string) __('capell-ai-orchestrator::connect.search_words')];
    }

    public function mount(): void
    {
        $settings = resolve(AIOrchestratorSettings::class);

        // A new site is offered the first service, and not the one its settings happened to be made with.
        if ($this->isConnected() || $settings->ai_api_key !== '') {
            $this->service = AiModels::service($settings->ai_provider);
        }

        $this->showModel($this->savedModel($settings));
        $limit = SpendCapSettings::current()->monthly_budget;
        $this->monthlyLimit = (string) ($limit > 0.0 ? $limit : SpendCapSettings::FIRST_KEY_MONTHLY_BUDGET);
    }

    #[Override]
    public function getTitle(): string
    {
        return (string) __('capell-ai-orchestrator::connect.title');
    }

    #[Override]
    public function getSubheading(): string
    {
        return (string) __('capell-ai-orchestrator::connect.subheading');
    }

    public function updatedService(): void
    {
        $this->service = $this->chosen()->value;
        $settings = resolve(AIOrchestratorSettings::class);
        $this->showModel(AiModels::service($settings->ai_provider) === $this->service ? $this->savedModel($settings) : '');
        $this->result = null;
        $this->resetValidation();
    }

    public function updatedModel(): void
    {
        $this->result = null;
    }

    public function updatedOtherModel(): void
    {
        $this->result = null;
    }

    public function test(#[SensitiveParameter] string $key = ''): void
    {
        $this->assertMayConnect();
        $this->checkModel();
        $this->tryOut(trim($key));
    }

    /** Never switches AI on with a key or a model that the service refuses. */
    public function save(#[SensitiveParameter] string $key = '', bool $switchOn = true): void
    {
        $this->assertMayConnect();

        $key = trim($key);
        $service = $this->chosen();
        $this->checkModel();

        if ($service->needsKey()) {
            $this->validate(
                ['monthlyLimit' => ['required', 'numeric', 'gt:0', 'max:' . self::HIGHEST_LIMIT]],
                attributes: ['monthlyLimit' => (string) __('capell-ai-orchestrator::connect.monthly_limit_name')],
            );

            if ($key === '' && ! $this->hasKeyFor($service)) {
                throw ValidationException::withMessages(['key' => (string) __('capell-ai-orchestrator::connect.key_missing', ['maker' => $service->maker()])]);
            }
        }

        if ($switchOn && ! $this->wasTested($key) && $this->tryOut($key)->refused) {
            return;
        }

        ConnectAiServiceAction::run($service, $key, $this->chosenModel(), $service->needsKey() ? (float) $this->monthlyLimit : SpendCapSettings::current()->monthly_budget, $switchOn);
        session()->forget(self::TESTED);

        Notification::make('capell-ai-service-saved')
            ->title((string) __('capell-ai-orchestrator::connect.' . ($switchOn ? 'saved_on' : 'saved_off'), ['service' => $service->label()]))
            ->success()
            ->send();

        // The bar at the top gets the assistant's button, or loses it.
        $this->redirect(self::getUrl());
    }

    /** Leaves everything else as it is saved, whatever is chosen on the screen at that moment. So the key stays. */
    public function switchOff(): void
    {
        $this->assertMayConnect();

        SaveSettingsAction::run(AIOrchestratorSettings::class, [
            'prompts' => [...resolve(AIOrchestratorSettings::class)->prompts, 'switched_on' => false],
        ]);
        app()->forgetInstance(AIOrchestratorRuntimeSettingsData::class);
        app()->forgetInstance(PrismProvider::class);

        Notification::make('capell-ai-service-saved')
            ->title((string) __('capell-ai-orchestrator::connect.saved_off'))
            ->success()
            ->send();

        $this->redirect(self::getUrl());
    }

    public function chosen(): AiService
    {
        return AiService::tryFrom($this->service) ?? AiService::Claude;
    }

    public function isConnected(): bool
    {
        return AiConnection::connected();
    }

    public function connectedService(): string
    {
        return AiService::from(AiModels::service(resolve(AIOrchestratorSettings::class)->ai_provider))->label();
    }

    /** Whether a key for this service is there already, on this screen or in the server's configuration. */
    public function hasKeyFor(AiService $service): bool
    {
        $settings = resolve(AIOrchestratorSettings::class);
        $ofServer = config('prism.providers.' . $service->value . '.api_key');

        return ($settings->ai_api_key !== '' && AiModels::service($settings->ai_provider) === $service->value)
            || (is_string($ofServer) && trim($ofServer) !== '');
    }

    /** @return array<string, string> */
    public function modelOptions(): array
    {
        $service = $this->chosen();
        $recommended = AiModels::recommended($service->value);
        $names = $service->models();
        $allowed = $this->allowedModels();
        $options = $allowed === [] || in_array($recommended, $allowed, true)
            ? ['' => (string) __('capell-ai-orchestrator::connect.model_recommended', ['model' => $names[$recommended] ?? $recommended])]
            : [];

        foreach ($allowed === [] ? array_keys($names) : $allowed as $model) {
            if ($model !== $recommended && ! AiModels::belongsElsewhere($service->value, $model)) {
                $options[$model] = $names[$model] ?? $model;
            }
        }

        return $allowed === [] ? [...$options, self::OTHER_MODEL => (string) __('capell-ai-orchestrator::connect.model_other')] : $options;
    }

    public function currency(): string
    {
        $currency = config('capell-ai-spend-caps.currency', 'USD');

        return is_string($currency) ? $currency : 'USD';
    }

    public function stopsAtLimit(): bool
    {
        return SpendCapSettings::current()->hard_stop;
    }

    /** Answers come through the queue. Where jobs run at once, within the request, the assistant would never answer. */
    public function hasNoQueue(): bool
    {
        return AiQueue::runsAtOnce() && config('capell-ai-orchestrator.prism.require_queue_for_web') === true;
    }

    public function moreSettingsUrl(): string
    {
        return ExtensionsPage::getUrl(['manage' => 'capell-app/ai-orchestrator', 'surface' => 'ai-orchestrator']);
    }

    private function assertMayConnect(): void
    {
        abort_unless(self::canAccess(), 403);
    }

    private function tryOut(#[SensitiveParameter] string $key): AiServiceTestData
    {
        $id = auth()->id();
        $test = TestAiServiceAction::run($this->chosen(), $key, $this->chosenModel(), $id);
        $this->result = ['answered' => $test->answered, 'refused' => $test->refused, 'message' => $test->message];

        $test->answered ? session()->put(self::TESTED, $this->fingerprint($key)) : session()->forget(self::TESTED);

        return $test;
    }

    private function wasTested(#[SensitiveParameter] string $key): bool
    {
        $tested = session()->get(self::TESTED);

        return is_string($tested) && hash_equals($tested, $this->fingerprint($key));
    }

    /** Kept on the server only, so that Save does not pay for a second test. */
    private function fingerprint(#[SensitiveParameter] string $key): string
    {
        $secret = config('app.key');

        return hash_hmac('sha256', implode("\n", [$this->chosen()->value, $this->chosenModel(), $key]), is_string($secret) ? $secret : '');
    }

    private function chosenModel(): string
    {
        return trim($this->model === self::OTHER_MODEL ? $this->otherModel : $this->model);
    }

    private function checkModel(): void
    {
        $service = $this->chosen();
        $options = array_map(strval(...), array_keys($this->modelOptions()));
        $this->validate(
            ['model' => [Rule::in($options)], 'otherModel' => [Rule::requiredIf($this->model === self::OTHER_MODEL), 'string', 'max:100']],
            attributes: ['model' => (string) __('capell-ai-orchestrator::connect.model'), 'otherModel' => (string) __('capell-ai-orchestrator::connect.other_model')],
        );

        if (AiModels::belongsElsewhere($service->value, $this->chosenModel())) {
            throw ValidationException::withMessages(['otherModel' => (string) __('capell-ai-orchestrator::package.settings_model_elsewhere', ['model' => $this->chosenModel(), 'recommended' => AiModels::recommended($service->value)])]);
        }
    }

    private function savedModel(AIOrchestratorSettings $settings): string
    {
        $saved = $settings->prompts['model'] ?? null;
        $model = is_string($saved) && trim($saved) !== '' ? trim($saved) : trim($settings->ai_model);

        return AiModels::belongsElsewhere($this->service, $model) || $model === AiModels::recommended($this->service) ? '' : $model;
    }

    private function showModel(string $model): void
    {
        $options = $this->modelOptions();
        $isListed = array_key_exists($model, $options) && $model !== self::OTHER_MODEL;
        $this->model = match (true) {
            $isListed => $model,
            $model !== '' && array_key_exists(self::OTHER_MODEL, $options) => self::OTHER_MODEL,
            default => (string) (array_key_first($options) ?? ''),
        };
        $this->otherModel = $this->model === self::OTHER_MODEL ? $model : '';
    }

    /** @return list<string> */
    private function allowedModels(): array
    {
        $allowed = resolve(AIOrchestratorSettings::class)->prompts['allowed_models'] ?? [];

        return is_array($allowed) ? array_values(array_filter($allowed, static fn (mixed $model): bool => is_string($model) && trim($model) !== '')) : [];
    }
}
