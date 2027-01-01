<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Actions\PageQuestions\AnswerPageQuestionAction;
use Capell\AIOrchestrator\Data\PageQuestions\PageQuestionData;
use Capell\AIOrchestrator\Exceptions\AiServiceRefusedException;
use Capell\AIOrchestrator\Exceptions\PageQuestionRefusedException;
use Capell\AIOrchestrator\Health\AiOrchestratorHealthCheck;
use Capell\AIOrchestrator\Settings\AIOrchestratorSettings;
use Capell\AIOrchestrator\Support\Ai\AiModels;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Tests\Fixtures\AiServicesStandIn;
use Capell\AiSpendCaps\Actions\BuildSpendReportAction;
use Capell\AiSpendCaps\Support\ModelPrices;
use Capell\Core\Support\CapellSiteSpecSchema;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Prism;
use Spatie\LaravelSettings\Migrations\SettingsMigration;
use Spatie\LaravelSettings\Migrations\SettingsMigrator;

beforeEach(function (): void {
    test()->registerAndMigrateSettings(
        ['2026_05_10_190871_01_create_ai-orchestrator_settings'],
        dirname(__DIR__, 2) . '/database/settings',
    );
    Cache::flush();
    app()->instance('prism', new Prism);
});

/** What the AI settings screen saves. An empty model is what most sites have. */
function chooseAiService(string $service, ?string $model = null): void
{
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->ai_provider = $service;
    $settings->ai_api_key = $service === 'ollama' ? '' : 'not-a-real-key';

    $prompts = [...$settings->prompts, 'spend_monthly_budget' => 10];
    if ($model !== null) {
        $prompts['model'] = $model;
    }

    $settings->prompts = $prompts;
    $settings->save();

    app()->forgetScopedInstances();
}

function askAboutBread(): string
{
    return AnswerPageQuestionAction::run(
        new PageQuestionData('Is anything unclear?', 'We bake bread every morning.', [['question' => 'Hello?', 'answer' => 'Hello.']], siteId: 7, words: ['a1' => 'We bake']),
        3,
        'ask-1',
    )->answer;
}

function whyNoAnswer(): string
{
    try {
        askAboutBread();
    } catch (PageQuestionRefusedException $pageQuestionRefusedException) {
        return $pageQuestionRefusedException->explanation ?? $pageQuestionRefusedException->problem->value;
    }

    return '';
}

/** A migration as the site runs it, on the database it has. */
function leaveSwitchedOffModels(): void
{
    $migration = require dirname(__DIR__, 2) . '/database/settings/2026_12_29_000001_01_leave_ai_models_that_openai_switches_off.php';
    throw_unless($migration instanceof SettingsMigration, RuntimeException::class);
    $migration->up();
    app()->forgetInstance(AIOrchestratorSettings::class);
    app()->forgetScopedInstances();
}

it('gives the answer of each service, also when nobody chose a model', function (string $service, ?string $model): void {
    chooseAiService($service, $model);
    AiServicesStandIn::answering('{"answer":"Say when you open.","suggestions":[],"changes":[]}');

    expect(askAboutBread())->toBe('Say when you open.');
})->with([
    'OpenAI' => ['openai', null],
    'OpenAI, GPT-6.2' => ['openai', 'gpt-6.2-sol'],
    'OpenAI, until it is switched off' => ['openai', 'gpt-4o'],
    'Claude' => ['anthropic', null],
    'Claude 4.7' => ['anthropic', 'claude-opus-4-7'],
    'Claude 4.6' => ['anthropic', 'claude-opus-4-6'],
    'Gemini' => ['gemini', null],
    'Gemini 3.8 Flash' => ['gemini', 'gemini-3.8-flash'],
    'Ollama' => ['ollama', null],
]);

it('writes plain text with each service', function (string $service): void {
    chooseAiService($service);
    AiServicesStandIn::answering('Fresh bread, every morning');

    expect(resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'A title?']], 'temperature' => 0.7])->content)
        ->toBe('Fresh bread, every morning');
})->with(['openai', 'anthropic', 'gemini', 'ollama']);

it('gets a whole site description from Claude, whose own rules refuse the schema', function (): void {
    chooseAiService('anthropic');
    AiServicesStandIn::answering("```json\n{\"site\":{\"name\":\"Bakery\"}}\n```");

    $answer = resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'A bakery']], 'response_schema' => CapellSiteSpecSchema::toArray()]);

    expect(json_decode($answer->content, true))->toBe(['site' => ['name' => 'Bakery']]);
});

it('never asks another service for a model of OpenAI, whatever the server names', function (string $service): void {
    config(['capell-ai-orchestrator.prism.model' => 'gpt-4o']);
    chooseAiService($service, 'gpt-6-luna');
    $services = AiServicesStandIn::answering('Fine');

    expect(resolve(PrismProvider::class)->chat(['model' => 'gpt-4o', 'messages' => [['role' => 'user', 'content' => 'Hello']]])->content)->toBe('Fine')
        ->and($services->requests)->toHaveCount(1);
})->with(['anthropic', 'gemini', 'ollama']);

it('takes a model the site allows when the recommended one is not among them', function (): void {
    chooseAiService('openai');
    $settings = resolve(AIOrchestratorSettings::class);
    $settings->prompts = [...$settings->prompts, 'allowed_models' => ['gpt-6.2-sol']];
    $settings->save();

    app()->forgetScopedInstances();

    expect(resolve(PrismProvider::class)->model())->toBe('gpt-6.2-sol');
});

it('takes an allowed model that stays before one that is switched off', function (): void {
    expect(AiModels::choose('openai', ['gpt-4o', 'gpt-6.2-sol']))->toBe('gpt-6.2-sol')
        ->and(AiModels::choose('openai', ['gpt-4o']))->toBe('gpt-4o');
});

it('keeps what the service says about a key out of the failure that a queue writes to the log', function (): void {
    chooseAiService('openai');
    AiServicesStandIn::answering('');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => ['message' => 'Incorrect API key provided: sk-part']], 401)]);

    $written = rescue(
        static fn (): AiResponse => resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'A title?']]]),
        static fn (Throwable $exception): string => (string) $exception,
        false,
    );

    expect($written)->toBeString()->not->toContain('sk-part');
});

it('keeps the words of a service from the person, and logs them without the key and the prompt', function (int $status): void {
    $log = Log::spy();
    chooseAiService('openai');
    AiServicesStandIn::answering('');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => ['message' => 'Strange input: Our secret launch is on Monday. Key not-a-real-key or sk-proj-****abcd']], $status)]);

    $failure = null;

    try {
        resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => "Improve this:\nOur secret launch is on Monday."]], 'max_attempts' => 1]);
    } catch (AiServiceRefusedException $aiServiceRefusedException) {
        $failure = $aiServiceRefusedException;
    }

    // The whole of it, with what came before it, as a queue writes it down.
    expect($failure)->toBeInstanceOf(AiServiceRefusedException::class)
        ->and((string) $failure)->not->toContain('Strange input')->not->toContain('secret launch')->not->toContain('not-a-real-key')->not->toContain('abcd');
    $logged = '';
    $log->shouldHaveReceived('warning')->withArgs(function (string $message, array $context) use (&$logged): bool {
        $logged .= json_encode($context, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);

        return true;
    });
    expect($logged)->toContain('Strange input')->not->toContain('secret launch')->not->toContain('not-a-real-key')->not->toContain('abcd');
})->with(['a refusal that nobody foresaw' => 400, 'a fault of the service' => 500]);

it('tells the person why the service refused, and asks it only once', function (string $service, int $status, array $answer, string $why): void {
    chooseAiService($service);
    AiServicesStandIn::answering('');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response($answer, $status)]);

    expect(whyNoAnswer())->toContain($why);
    Http::assertSentCount(1);

    // Writing a title may try again, but not when nothing will change by itself.
    expect(fn () => resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'A title?']]]))->toThrow(RuntimeException::class);
    Http::assertSentCount(2);
})->with([
    'OpenAI, key' => ['openai', 401, ['error' => ['message' => 'Incorrect API key provided']], 'key_refused'],
    'OpenAI, model' => ['openai', 404, ['error' => ['code' => 'model_not_found']], 'does not know the model gpt-6-luna'],
    'OpenAI, credit' => ['openai', 429, ['error' => ['type' => 'insufficient_quota', 'code' => 'credit_balance_exhausted']], 'OpenAI has no credit left'],
    'OpenAI, limit' => ['openai', 429, ['error' => ['type' => 'insufficient_quota', 'code' => 'project_spend_limit_exceeded']], 'spending limit'],
    'Claude, key' => ['anthropic', 401, ['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 'key_refused'],
    'Claude, model' => ['anthropic', 404, ['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model']], 'does not know the model claude-sonnet-5-6'],
    'Claude, credit' => ['anthropic', 402, ['type' => 'error', 'error' => ['type' => 'billing_error', 'message' => 'x']], 'Anthropic has no credit left'],
    'Claude, own limit' => ['anthropic', 400, ['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => 'You have reached your specified API usage limits.']], 'spending limit'],
    'Claude, limit of the plan' => ['anthropic', 429, ['type' => 'error', 'error' => ['type' => 'rate_limit_error', 'message' => 'x', 'details' => ['error_code' => 'enforced_spend_limit_reached']]], 'spending limit'],
    'Gemini, key' => ['gemini', 400, ['error' => ['status' => 'INVALID_ARGUMENT', 'message' => 'API key not valid. Please pass a valid API key.']], 'key_refused'],
    'Gemini, model' => ['gemini', 404, ['error' => ['status' => 'NOT_FOUND', 'message' => 'x']], 'does not know the model gemini-helium'],
    'Gemini, credit' => ['gemini', 402, ['error' => ['code' => 'payment_required']], 'Google Gemini has no credit left'],
    'Ollama, model not fetched' => ['ollama', 404, ['error' => 'model not found'], 'does not know the model gemma4'],
]);

it('says that a service is busy, after it tried again', function (): void {
    config(['capell-ai-orchestrator.prism.retry_delay_ms' => 0]);
    chooseAiService('openai');
    AiServicesStandIn::answering('');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['error' => ['code' => 'rate_limit_exceeded']], 429)]);

    expect(fn () => resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'A title?']]]))
        ->toThrow(RuntimeException::class, 'OpenAI takes no more requests just now');
    Http::assertSentCount(3);
});

it('counts an answer of a current model at its own price', function (string $service, float $dollars): void {
    chooseAiService($service);
    AiServicesStandIn::answering('{"answer":"Yes.","suggestions":[],"changes":[]}');

    // 1,000 tokens in and 200 out, at the price for a million on the maker's page.
    askAboutBread();

    $month = CarbonImmutable::now()->startOfMonth();
    expect(BuildSpendReportAction::run($month, $month->addMonth())->total)->toEqualWithDelta($dollars, 0.000001);
})->with(['OpenAI' => ['openai', 0.0002], 'Claude' => ['anthropic', 0.004], 'Gemini' => ['gemini', 0.003], 'Ollama' => ['ollama', 0.0]]);

it('counts what Gemini thought as part of its answer, because Google charges for it', function (): void {
    chooseAiService('gemini');
    AiServicesStandIn::answering('');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response([
        'candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Fine']]]]],
        'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 20, 'thoughtsTokenCount' => 300],
    ])]);

    expect(resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'Hello']]])->tokensUsed)->toBe(330);
});

it('asks a price for a model with the name of a free one when somebody else runs it', function (string $service, bool $free): void {
    chooseAiService($service);

    expect(ModelPrices::fromConfig()->estimate('mistral-large', 1_000_000, 0) === 0.0)->toBe($free);
})->with(['a paid host behind the OpenAI setting' => ['openai', false], 'the own server' => ['ollama', true]]);

it('gives room to think only to a model that thinks, and sends no more than it counts', function (string $model, int $room): void {
    chooseAiService('openai', $model);
    AiServicesStandIn::answering('Fine');

    resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'Hello']], 'max_tokens' => 20]);

    Http::assertSent(static fn (Request $request): bool => $request['max_output_tokens'] === $room);
})->with(['thinks' => ['gpt-6-luna', 4020], 'does not' => ['gpt-4o', 20]]);

it('gives room to a Gemini model that takes a temperature and thinks as well', function (): void {
    chooseAiService('gemini', 'gemini-2.5-flash');
    AiServicesStandIn::answering('Fine');
    Http::swap(new Factory);
    Http::fake(['*' => Http::response(['candidates' => [['finishReason' => 'STOP', 'content' => ['parts' => [['text' => 'Fine']]]]], 'usageMetadata' => ['promptTokenCount' => 1, 'candidatesTokenCount' => 1]])]);

    resolve(PrismProvider::class)->chat(['messages' => [['role' => 'user', 'content' => 'Hello']], 'max_tokens' => 20]);

    Http::assertSent(static fn (Request $request): bool => data_get($request->data(), 'generationConfig.maxOutputTokens') === 4020);
});

it('prices the smaller model of a family as itself', function (): void {
    $prices = ModelPrices::fromConfig();

    expect($prices->estimate('gpt-5.4-mini', 1_000_000, 0))->toBe(0.75)
        ->and($prices->estimate('claude-opus-4-8', 1_000_000, 0))->toBe(5.0)
        ->and($prices->estimate('claude-haiku-4-5-20251001', 0, 1_000_000))->toBe(5.0);
});

it('moves a site off the two models that OpenAI switches off, and leaves every other choice', function (string $saved, string $stored, string $used): void {
    $migrator = resolve(SettingsMigrator::class);
    $migrator->update('ai-orchestrator.ai_model', static fn (): string => $saved);
    chooseAiService('openai', $saved);

    // A second time changes nothing more.
    leaveSwitchedOffModels();
    leaveSwitchedOffModels();

    $settings = resolve(AIOrchestratorSettings::class);
    expect($settings->ai_model)->toBe($stored)
        ->and($settings->prompts['model'] ?? '')->toBe($stored)
        ->and($settings->prompts['spend_monthly_budget'])->toBe(10)
        ->and($settings->ai_api_key)->toBe('not-a-real-key')
        ->and(resolve(PrismProvider::class)->model())->toBe($used);
})->with([
    'put there by the installation' => ['gpt-4o', '', 'gpt-6-luna'],
    'the small one' => ['gpt-4o-mini', '', 'gpt-6-luna'],
    'a dated one that somebody chose' => ['gpt-4o-2024-08-06', 'gpt-4o-2024-08-06', 'gpt-4o-2024-08-06'],
    'another one' => ['gpt-6.2-sol', 'gpt-6.2-sol', 'gpt-6.2-sol'],
]);

it('moves the saved picture model that OpenAI switched off, and leaves another one', function (string $saved, string $stored): void {
    resolve(SettingsMigrator::class)->update('ai-orchestrator.image_model', static fn (): string => $saved);

    leaveSwitchedOffModels();

    expect(resolve(AIOrchestratorSettings::class)->image_model)->toBe($stored);
})->with([['dall-e-3', ''], ['dall-e-2', ''], ['gpt-image-2.5-sunburst', 'gpt-image-2.5-sunburst']]);

it('makes a picture with the chosen model while it is there, and with the recommended one after that', function (?string $chosen, string $used): void {
    $this->travelTo('2026-12-29');

    expect(AiModels::forPictures($chosen))->toBe($used);
})->with([
    'none chosen' => [null, 'gpt-image-2.6-flare'],
    'gone since May' => ['dall-e-3', 'gpt-image-2.6-flare'],
    'gone since December' => ['gpt-image-1-mini', 'gpt-image-2.6-flare'],
    'there until February' => ['gpt-image-2', 'gpt-image-2'],
]);

it('names a model in Site health from 60 days before its end', function (string $today, bool $quiet): void {
    chooseAiService('openai', 'gpt-5.1');
    AiServicesStandIn::answering('');
    $this->travelTo($today);

    expect((new AiOrchestratorHealthCheck)->modelsCheck()->passed)->toBe($quiet);
})->with(['three months before' => ['2026-12-29', true], 'a month before' => ['2027-03-01', false], 'after it' => ['2027-04-02', false]]);

it('names in Site health where a model is set that its maker switches off', function (array $config, string $place): void {
    chooseAiService('openai');
    AiServicesStandIn::answering('');
    expect((new AiOrchestratorHealthCheck)->modelsCheck()->passed)->toBeTrue();

    config($config);
    app()->forgetScopedInstances();
    $check = (new AiOrchestratorHealthCheck)->modelsCheck();

    expect($check->passed)->toBeFalse()
        ->and($check->isCriticalFailure())->toBeFalse()
        ->and($check->message)->toContain($place);
})->with([
    'the .env file' => [['capell-ai-orchestrator.prism.model' => 'gpt-4o'], 'AI_MODEL'],
    'a model that is already gone' => [['capell-ai-orchestrator.prism.model' => 'gpt-5-mini'], 'AI_MODEL'],
    'one feature' => [['capell-ai-orchestrator.features.ai_creator.model' => 'gpt-4o'], 'features.ai_creator.model'],
    'translations' => [['capell-translation-manager.ai.model' => 'gpt-4o-mini'], 'CAPELL_TRANSLATION_MANAGER_AI_MODEL'],
    'pictures' => [['capell-ai-orchestrator.prism.image_model' => 'dall-e-3'], 'AI_IMAGE_MODEL'],
]);
