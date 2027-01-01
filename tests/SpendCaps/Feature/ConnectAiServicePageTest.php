<?php

declare(strict_types=1);

use Capell\Admin\Filament\Pages\ExtensionsPage;
use Capell\AIOrchestrator\Filament\Pages\AIOrchestratorCapabilityCatalogPage;
use Capell\AIOrchestrator\Filament\Pages\ConnectAiServicePage;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\AiConnection;
use Capell\AIOrchestrator\Tests\Fixtures\AiServicesStandIn;
use Capell\AIOrchestrator\Tests\Fixtures\AssistantSite;
use Capell\AiSpendCaps\Settings\SpendCapSettings;
use Capell\Core\Models\Site;
use Capell\Tests\Support\Concerns\CreatesAdminUser;
use Illuminate\Http\Client\Factory;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

uses(CreatesAdminUser::class);

beforeEach(function (): void {
    AssistantSite::open();
    $this->actingAsAdmin();
});

afterEach(function (): void {
    auth()->logout();
    AssistantSite::close();
});

function connectScreen(): Testable
{
    AssistantSite::nextRequest();

    return Livewire::test(ConnectAiServicePage::class);
}

/** The page, and what Livewire sends along with it. */
function sentToBrowser(Testable $screen): string
{
    return $screen->html() . json_encode([$screen->__get('snapshot'), $screen->__get('effects')], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
}

function savedAi(): AIOrchestratorSettings
{
    AssistantSite::nextRequest();

    return resolve(AIOrchestratorSettings::class);
}

/** A service that refuses the key. */
function serviceRefusesKey(): void
{
    AiServicesStandIn::answering('');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key ' . AssistantSite::KEY]], 401)]);
}

it('opens for whoever may change the settings of extensions, and for nobody else', function (): void {
    $site = Site::factory()->createOne();
    $this->actingAs(AssistantSite::person($site, [ExtensionsPage::MANAGE_PERMISSION]));
    connectScreen()->assertOk();

    $this->actingAs(AssistantSite::person($site, ['View:AIOrchestratorCapabilityCatalogPage', 'Update:Page']));
    connectScreen()->assertForbidden();
});

it('refuses a test and a save when the right went while the screen was open', function (string $method): void {
    $service = AiServicesStandIn::answering('{"answer":"ready"}');
    $screen = connectScreen();
    $this->actingAs(AssistantSite::person(Site::factory()->createOne(), ['Update:Page']));

    $screen->call($method, AssistantSite::KEY)->assertForbidden();

    expect($service->requests)->toBe([])
        ->and(savedAi()->ai_api_key)->toBe('');
})->with(['test', 'save', 'switchOff']);

it('tests a key with the recommended model and saves nothing', function (string $name, string $host, string $model): void {
    $service = AiServicesStandIn::answering('{"answer":"ready"}');

    connectScreen()->set('service', $name)->call('test', AssistantSite::KEY)->assertSet('result.answered', true);

    expect($service->requests)->toHaveCount(1)
        ->and(parse_url($service->requests[0]->url(), PHP_URL_HOST))->toBe($host)
        ->and($service->requests[0]->url() . $service->requests[0]->body())->toContain($model)
        ->and(savedAi()->ai_api_key)->toBe('')
        ->and(AiConnection::connected())->toBeFalse()
        // The makers send a bill for this one too.
        ->and(AIGenerationHistory::query()->sole()->total_tokens)->toBeGreaterThan(0);
})->with([
    'Claude' => ['anthropic', 'anthropic.test', 'claude-sonnet-5-6'],
    'GPT' => ['openai', 'openai.test', 'gpt-6-luna'],
    'Gemini' => ['gemini', 'gemini.test', 'gemini-helium'],
]);

it('switches AI on with a limit, and keeps the other AI settings', function (): void {
    AssistantSite::connect(key: '', monthlyLimit: 0, prompts: ['brand_voice' => 'Warm and short']);
    $service = AiServicesStandIn::answering('{"answer":"ready"}');

    connectScreen()->set('service', 'anthropic')->set('monthlyLimit', '25')->call('test', AssistantSite::KEY)->call('save', AssistantSite::KEY)->assertHasNoErrors();

    expect(savedAi()->ai_provider)->toBe('anthropic')
        ->and(savedAi()->ai_api_key)->toBe(AssistantSite::KEY)
        ->and(savedAi()->prompts['brand_voice'])->toBe('Warm and short')
        ->and(SpendCapSettings::current()->monthly_budget)->toBe(25.0)
        ->and(AiConnection::answersPageQuestions())->toBeTrue()
        // What was tested a moment ago is not paid for twice.
        ->and($service->requests)->toHaveCount(1);
});

it('does not switch AI on with a key the service refuses, and can keep the key for later', function (): void {
    serviceRefusesKey();
    $screen = connectScreen()->set('service', 'anthropic')->call('save', AssistantSite::KEY)->assertSet('result.refused', true);

    expect(savedAi()->ai_api_key)->toBe('')
        ->and(AiConnection::connected())->toBeFalse();

    $screen->call('save', AssistantSite::KEY, false);

    expect(savedAi()->ai_api_key)->toBe(AssistantSite::KEY)
        ->and(AiConnection::connected())->toBeFalse();
});

it('never shows, logs or sends back the key', function (Closure $serviceIs): void {
    $logged = '';
    Event::listen(MessageLogged::class, function (MessageLogged $message) use (&$logged): void {
        $logged .= $message->message . print_r(array_map(static fn (mixed $value): string => $value instanceof Throwable ? (string) $value : (string) json_encode($value), $message->context), true);
    });
    $serviceIs();
    $screen = connectScreen()->set('service', 'anthropic');

    foreach ([['test'], ['save'], ['save', false]] as $call) {
        $screen->call($call[0], AssistantSite::KEY, ...array_slice($call, 1));
        expect(sentToBrowser($screen) . json_encode(session()->all()))->not->toContain(AssistantSite::KEY);
    }

    $again = connectScreen();
    expect(savedAi()->ai_api_key)->toBe(AssistantSite::KEY)
        ->and(sentToBrowser($again))->not->toContain(AssistantSite::KEY)->toContain(__('capell-ai-orchestrator::connect.key_saved'))
        ->and($logged)->toContain('AI')->not->toContain(AssistantSite::KEY)
        ->and(json_encode(DB::table('settings')->get()))->not->toContain(AssistantSite::KEY);
})->with([
    'a service that answers' => [fn (): AiServicesStandIn => AiServicesStandIn::answering('{"answer":"ready"}')],
    'a service that refuses the key' => [serviceRefusesKey(...)],
    'a service that is not there' => [function (): void {
        AiServicesStandIn::answering('');
        Http::swap(new Factory);
        Http::fake(['*' => Http::failedConnection('No route for ' . AssistantSite::KEY)]);
    }],
]);

it('never gives a key to another maker', function (): void {
    AssistantSite::connect('anthropic');
    $service = AiServicesStandIn::answering('{"answer":"ready"}');
    $screen = connectScreen()->set('service', 'openai');

    $screen->call('test')->assertSet('result.answered', false);
    $screen->call('save')->assertHasErrors('key');

    expect($service->requests)->toBe([])
        ->and(savedAi()->ai_provider)->toBe('anthropic');

    // The free one on the own server needs none, so the old key does not stay behind either.
    $screen->set('service', 'ollama')->call('save')->assertHasNoErrors();

    expect(savedAi()->ai_provider)->toBe('ollama')
        ->and(savedAi()->ai_api_key)->toBe('')
        ->and(json_encode($service->requests[0]->headers()))->not->toContain(AssistantSite::KEY);
});

it('switches AI off and keeps the key, whatever is chosen on the screen', function (string $chosen, string $limit): void {
    AssistantSite::connect('anthropic', prompts: ['brand_voice' => 'Warm and short']);
    $service = AiServicesStandIn::answering('{"answer":"ready"}');

    connectScreen()->set('service', $chosen)->set('monthlyLimit', $limit)->call('switchOff')->assertHasNoErrors();

    expect(savedAi()->ai_provider)->toBe('anthropic')
        ->and(savedAi()->ai_api_key)->toBe(AssistantSite::KEY)
        ->and(savedAi()->prompts['brand_voice'])->toBe('Warm and short')
        ->and(AiConnection::connected())->toBeFalse()
        ->and($service->requests)->toBe([]);
})->with([
    'the connected service' => ['anthropic', '10'],
    'another service, looked at' => ['openai', '10'],
    'the free one' => ['ollama', '10'],
    'no monthly limit in the field' => ['anthropic', ''],
]);

it('takes an empty key for the one that is saved', function (): void {
    AssistantSite::connect('anthropic');
    $service = AiServicesStandIn::answering('{"answer":"ready"}');

    connectScreen()->set('model', 'claude-haiku-5-5')->call('save')->assertHasNoErrors();

    expect(savedAi()->ai_api_key)->toBe(AssistantSite::KEY)
        ->and($service->requests[0]->body())->toContain('claude-haiku-5-5')
        ->and($service->requests[0]->header('x-api-key'))->toBe([AssistantSite::KEY]);
});

it('wants a monthly limit for a service that sends a bill', function (string $limit): void {
    $service = AiServicesStandIn::answering('{"answer":"ready"}');

    connectScreen()->set('service', 'anthropic')->set('monthlyLimit', $limit)->call('save', AssistantSite::KEY)->assertHasErrors('monthlyLimit');

    expect($service->requests)->toBe([])
        ->and(AiConnection::connected())->toBeFalse();
})->with(['', '0', '-5', 'much']);

it('sends no test when the monthly limit is used up, and takes a higher one', function (): void {
    AssistantSite::connect('anthropic', monthlyLimit: 1);
    AIGenerationHistory::query()->create(['action' => 'page_question', 'model' => 'unpriced-model', 'prompt_tokens' => 1_000_000, 'completion_tokens' => 0, 'total_tokens' => 1_000_000, 'duration' => 1, 'failed' => false]);
    $service = AiServicesStandIn::answering('{"answer":"ready"}');
    $screen = connectScreen();

    $screen->call('test')->assertSet('result.answered', false)->assertSee(__('capell-ai-orchestrator::spend-caps.denied_monthly_budget'));
    expect($service->requests)->toBe([]);

    $screen->set('monthlyLimit', '50')->call('save')->assertHasNoErrors();
    AssistantSite::nextRequest();
    expect(SpendCapSettings::current()->monthly_budget)->toBe(50.0)
        ->and(AiConnection::connected())->toBeTrue();
});

it('refuses a model of another maker', function (): void {
    $service = AiServicesStandIn::answering('{"answer":"ready"}');

    connectScreen()->set('service', 'anthropic')->set('model', 'other')->set('otherModel', 'gpt-6-luna')->call('test', AssistantSite::KEY)->assertHasErrors('otherModel');

    expect($service->requests)->toBe([]);
});

it('is the one menu item of AI for people who may open it', function (): void {
    expect(ConnectAiServicePage::shouldRegisterNavigation())->toBeTrue()
        ->and(AIOrchestratorCapabilityCatalogPage::shouldRegisterNavigation())->toBeFalse();

    $this->actingAs(AssistantSite::person(Site::factory()->createOne(), ['View:AIOrchestratorCapabilityCatalogPage']));
    expect(ConnectAiServicePage::canAccess())->toBeFalse()
        ->and(AIOrchestratorCapabilityCatalogPage::shouldRegisterNavigation())->toBeTrue();
});

it('says that the assistant needs a queue where the site has none', function (string $driver, bool $said): void {
    config(['queue.default' => 'of-the-site', 'queue.connections.of-the-site.driver' => $driver, 'capell-ai-orchestrator.queue.connection' => null]);

    expect(str_contains(connectScreen()->html(), 'data-capell-ai-no-queue'))->toBe($said);
})->with([['sync', true], ['database', false]]);
