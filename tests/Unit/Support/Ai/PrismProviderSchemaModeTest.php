<?php

declare(strict_types=1);

use Capell\AIOrchestrator\Data\Ai\ProviderCallAllowanceData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Enums\Ai\ContractRefusal;
use Capell\AIOrchestrator\Enums\Ai\ExecutionValidity;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\AIOrchestrator\Exceptions\AiProviderOutputTruncatedException;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Support\Ai\AIGenerationCache;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Capell\AIOrchestrator\Tests\Fixtures\AcceptingProviderOutputValidator;
use Capell\AiSpendCaps\Actions\BuildSpendReportAction;
use Capell\Core\Support\CapellSiteSpecSchema;
use Capell\Tests\Support\LaravelDefaultCache;
use Carbon\CarbonImmutable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Structured\Request as StructuredRequest;
use Prism\Prism\Structured\Response as StructuredResponse;
use Prism\Prism\Testing\PrismFake;
use Prism\Prism\ValueObjects\Meta;
use Prism\Prism\ValueObjects\Usage;

/** @return array<string, mixed> */
function schemaModeSchema(): array
{
    return ['type' => 'object', 'properties' => ['name' => ['type' => 'string']], 'required' => ['name']];
}

function schemaModeResponse(string $json, FinishReason $finish = FinishReason::Stop): StructuredResponse
{
    $decoded = json_decode($json, true);

    return new StructuredResponse(collect(), $json, is_array($decoded) ? $decoded : null, $finish, new Usage(11, 7), new Meta('schema-run', 'model-x'));
}

function schemaModeProvider(): PrismProvider
{
    Cache::flush();
    app()->instance('prism', new \Prism\Prism\Prism);

    return new PrismProvider(['provider' => 'openai', 'model' => 'model-x', 'max_retries' => 3, 'retry_delay_ms' => 0]);
}

it('sends a structured request carrying the schema when a response schema is given', function (): void {
    $provider = schemaModeProvider();
    $fake = Prism::fake([schemaModeResponse('{"name":"Bluefin"}')]);

    $response = $provider->chat(['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 50, 'response_schema' => schemaModeSchema()]);

    $fake->assertRequest(function (array $requests): void {
        $request = $requests[0];

        expect($request instanceof StructuredRequest)->toBeTrue()
            ->and($request instanceof StructuredRequest ? $request->schema()->toArray() : null)->toBe(schemaModeSchema());
    });
    expect($response->content)->toBe('{"name":"Bluefin"}');
});

it('does not reuse a cached or authorised request across different schemas', function (): void {
    $provider = schemaModeProvider();
    $messages = [['role' => 'user', 'content' => 'Describe']];

    $plain = $provider->managedRequestDigest(['messages' => $messages, 'max_tokens' => 50]);
    $schema = $provider->managedRequestDigest(['messages' => $messages, 'max_tokens' => 50, 'response_schema' => schemaModeSchema()]);
    $other = $provider->managedRequestDigest(['messages' => $messages, 'max_tokens' => 50, 'response_schema' => ['type' => 'object']]);

    expect($schema)->not->toBe($plain)
        ->and($other)->not->toBe($schema);
});

it('stops at a cut-off structured response instead of retrying it', function (): void {
    $provider = schemaModeProvider();
    $fake = Prism::fake([schemaModeResponse('{"name":"Blue', FinishReason::Length), schemaModeResponse('{"name":"Bluefin"}')]);

    expect(fn (): AiResponse => $provider->chat(['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 5, 'response_schema' => schemaModeSchema()]))
        ->toThrow(AiProviderOutputTruncatedException::class);

    $fake->assertCallCount(1);
});

it('counts the tokens of a cut-off answer towards the spend limits, without its words', function (): void {
    $provider = schemaModeProvider();
    Prism::fake([schemaModeResponse('{"name":"Blue', FinishReason::Length)]);

    expect(fn (): AiResponse => $provider->chat(['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 5, 'site_id' => 7, 'user_id' => 3, 'response_schema' => schemaModeSchema()]))
        ->toThrow(AiProviderOutputTruncatedException::class);

    $history = AIGenerationHistory::query()->sole();

    expect($history->only(['model', 'site_id', 'created_by_user_id', 'prompt_tokens', 'completion_tokens', 'total_tokens', 'failed', 'input', 'output']))->toBe([
        'model' => 'model-x', 'site_id' => 7, 'created_by_user_id' => 3, 'prompt_tokens' => 11, 'completion_tokens' => 7, 'total_tokens' => 18, 'failed' => true, 'input' => null, 'output' => null,
    ])
        ->and(BuildSpendReportAction::run(CarbonImmutable::now()->startOfMonth(), CarbonImmutable::now()->startOfMonth()->addMonth())->total)->toBeGreaterThan(0.0);
});

/** What OpenAI itself sends for a cut-off answer: Prism throws for it, where its stand-in gives a response. */
function cutOffOpenAiProvider(): PrismProvider
{
    $provider = schemaModeProvider();
    config(['prism.providers.openai' => ['url' => 'https://api.openai.test/v1', 'api_key' => 'not-a-real-key', 'organization' => null, 'project' => null]]);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'id' => 'resp-1', 'model' => 'model-x', 'status' => 'incomplete',
        'output' => [['type' => 'message', 'status' => 'incomplete', 'content' => [['type' => 'output_text', 'text' => '{"name":"Blue']]]],
        'usage' => ['input_tokens' => 11, 'output_tokens' => 20],
    ])]);

    return $provider;
}

it('counts a cut-off answer from OpenAI, and does not ask again', function (?array $schema): void {
    $provider = cutOffOpenAiProvider();

    expect(fn (): AiResponse => $provider->chat(['messages' => [['role' => 'user', 'content' => str_repeat('Word', 10)]], 'max_tokens' => 20, 'site_id' => 7, 'response_schema' => $schema]))
        ->toThrow(AiProviderOutputTruncatedException::class, 'The answer was cut off at the length limit, so it was not used.');

    Http::assertSentCount(1);
    $history = AIGenerationHistory::query()->sole();
    expect($history->completion_tokens)->toBe(4020)
        ->and($history->prompt_tokens)->toBeGreaterThanOrEqual(10)
        ->and($history->site_id)->toBe(7)
        ->and($history->failed)->toBeTrue();
})->with(['plain text' => [null], 'structured' => [schemaModeSchema()]]);

it('counts an answer that was charged for and lost, and keeps its words out of the log', function (Closure $reply): void {
    $log = Log::spy();
    $provider = schemaModeProvider();
    config(['prism.providers.openai' => ['url' => 'https://api.openai.test/v1', 'api_key' => 'not-a-real-key', 'organization' => null, 'project' => null]]);
    Http::preventStrayRequests();
    Http::fake(['*' => $reply()]);

    expect(fn (): AiResponse => $provider->chat(['messages' => [['role' => 'user', 'content' => str_repeat('Word', 10)]], 'max_tokens' => 20, 'max_attempts' => 1, 'site_id' => 7, 'response_schema' => schemaModeSchema()]))
        ->toThrow(Exception::class);

    $history = AIGenerationHistory::query()->sole();
    expect($history->only(['site_id', 'failed', 'output']))->toBe(['site_id' => 7, 'failed' => true, 'output' => null])
        ->and($history->completion_tokens)->toBe(4020)
        ->and($history->prompt_tokens)->toBeGreaterThanOrEqual(10);
    $log->shouldNotHaveReceived('warning', [Mockery::any(), Mockery::on(static fn (mixed $context): bool => str_contains((string) json_encode($context), 'Unpublished'))]);
})->with([
    'broken JSON' => [fn () => Http::response([
        'id' => 'resp-1', 'model' => 'model-x', 'status' => 'completed',
        'output' => [['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => '{"name":"Unpublished words']]]],
        'usage' => ['input_tokens' => 11, 'output_tokens' => 9],
    ])],
    'a refusal' => [fn () => Http::response([
        'id' => 'resp-1', 'model' => 'model-x', 'status' => 'completed',
        'output' => [['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'refusal', 'refusal' => 'No.']]]],
        'usage' => ['input_tokens' => 11, 'output_tokens' => 2],
    ])],
    'too slow' => [fn () => Http::failedConnection('cURL error 28: Operation timed out after 30001 milliseconds with 0 bytes received')],
]);

it('counts nothing for a connection that never came about', function (): void {
    $provider = schemaModeProvider();
    Http::preventStrayRequests();
    Http::fake(['*' => Http::failedConnection('cURL error 28: Connection timed out after 5001 milliseconds')]);

    expect(fn (): AiResponse => $provider->chat(['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_attempts' => 1, 'response_schema' => schemaModeSchema()]))
        ->toThrow(Exception::class);

    expect(AIGenerationHistory::query()->count())->toBe(0);
});

it('counts a cut-off answer from a Gemini model that thinks first, and does not ask again', function (string $answer): void {
    app()->instance('prism', new \Prism\Prism\Prism);
    config(['prism.providers.gemini' => ['url' => 'https://gemini.test/models', 'api_key' => 'not-a-real-key']]);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'candidates' => [['content' => ['parts' => [['text' => $answer]], 'role' => 'model'], 'finishReason' => 'MAX_TOKENS']],
        'usageMetadata' => ['promptTokenCount' => 11, 'candidatesTokenCount' => 5, 'thoughtsTokenCount' => 15, 'totalTokenCount' => 31],
    ])]);
    $provider = new PrismProvider(['provider' => 'gemini', 'model' => 'gemini-test', 'max_retries' => 3, 'retry_delay_ms' => 0]);

    expect(fn (): AiResponse => $provider->chat(['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 20, 'site_id' => 7, 'response_schema' => schemaModeSchema()]))
        ->toThrow(AiProviderOutputTruncatedException::class);

    Http::assertSentCount(1);
    $history = AIGenerationHistory::query()->sole();
    expect($history->only(['model', 'site_id', 'failed']))->toBe(['model' => 'gemini-test', 'site_id' => 7, 'failed' => true])
        // Google counts the answer and the thinking apart, and charges for both.
        ->and($history->completion_tokens)->toBe(20)
        ->and($history->prompt_tokens)->toBeGreaterThan(0);
})->with(['cut in the middle' => ['{"name":"Blue'], 'nothing written yet' => ['']]);

it('leaves the whole authorised length of a managed draft for the draft', function (): void {
    schemaModeProvider();
    config(['prism.providers.openai' => ['url' => 'https://api.openai.test/v1', 'api_key' => 'not-a-real-key', 'organization' => null, 'project' => null]]);
    Http::preventStrayRequests();
    Http::fake(['*' => Http::response([
        'id' => 'resp-1', 'model' => 'gpt-6-luna', 'status' => 'completed',
        'output' => [['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => 'A draft']]]],
        'usage' => ['input_tokens' => 11, 'output_tokens' => 9],
    ])]);
    $provider = new PrismProvider(['provider' => 'openai', 'model' => 'gpt-6-luna', 'max_retries' => 1]);
    $params = ['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 20];
    $validator = new AcceptingProviderOutputValidator;
    $authorization = new ProviderCallAuthorizationData('reservation', 'operation-1', 'stage-1', 1, 'call-key-4', $provider->managedRequestDigest($params), 'output', $validator->policyIdentity(), $validator->policyDigest(), new ProviderCallAllowanceData(1, 50, 20), CarbonImmutable::parse('2030-01-01T00:00:00+00:00'));

    $provider->authorizedChat($authorization, 'operation-1', 'stage-1', 1, 'output', $validator, $params);

    Http::assertSent(static fn (Request $request): bool => $request['max_output_tokens'] === 20 && data_get($request->data(), 'reasoning.effort') === 'none');
});

it('counts a cut-off managed answer from OpenAI once', function (): void {
    $provider = cutOffOpenAiProvider();
    $params = ['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 20, 'response_schema' => schemaModeSchema()];
    $validator = new AcceptingProviderOutputValidator;
    $authorization = new ProviderCallAuthorizationData('reservation', 'operation-1', 'stage-1', 1, 'call-key-3', $provider->managedRequestDigest($params), 'output', $validator->policyIdentity(), $validator->policyDigest(), new ProviderCallAllowanceData(3, 50, 20), CarbonImmutable::parse('2030-01-01T00:00:00+00:00'));

    $result = $provider->authorizedChat($authorization, 'operation-1', 'stage-1', 1, 'output', $validator, $params);

    Http::assertSentCount(1);
    expect($result->refusal)->toBe(ContractRefusal::ProviderOutcomeUnknown)
        ->and(AIGenerationHistory::query()->sole()->completion_tokens)->toBe(20);
});

it('refuses a cut-off managed structured response as terminal output truncation after one attempt', function (): void {
    $provider = schemaModeProvider();
    $fake = Prism::fake([schemaModeResponse('{"name":"Blue', FinishReason::Length), schemaModeResponse('{"name":"Bluefin"}')]);
    $params = ['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 20, 'response_schema' => schemaModeSchema()];
    $validator = new AcceptingProviderOutputValidator;
    $authorization = new ProviderCallAuthorizationData('reservation', 'operation-1', 'stage-1', 1, 'call-key', $provider->managedRequestDigest($params), 'output', $validator->policyIdentity(), $validator->policyDigest(), new ProviderCallAllowanceData(3, 50, 20), CarbonImmutable::parse('2030-01-01T00:00:00+00:00'));

    $result = $provider->authorizedChat($authorization, 'operation-1', 'stage-1', 1, 'output', $validator, $params);

    $fake->assertCallCount(1);
    expect($result->validity)->toBe(ExecutionValidity::Invalid)
        ->and($result->refusal)->toBe(ContractRefusal::OutputTruncated)
        ->and($result->retryClassification)->toBe(RetryClassification::Terminal);
});

it('treats a finished structured response that fails the validator as terminal without a second request', function (): void {
    $provider = schemaModeProvider();
    $fake = Prism::fake([schemaModeResponse('{"name":"Bluefin"}'), schemaModeResponse('{"name":"Bluefin"}')]);
    $params = ['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 20, 'response_schema' => schemaModeSchema()];
    $validator = new AcceptingProviderOutputValidator('a different required string');
    $authorization = new ProviderCallAuthorizationData('reservation', 'operation-1', 'stage-1', 1, 'call-key-2', $provider->managedRequestDigest($params), 'output', $validator->policyIdentity(), $validator->policyDigest(), new ProviderCallAllowanceData(3, 50, 20), CarbonImmutable::parse('2030-01-01T00:00:00+00:00'));

    $result = $provider->authorizedChat($authorization, 'operation-1', 'stage-1', 1, 'output', $validator, $params);

    $fake->assertCallCount(1);
    expect($result->validity)->toBe(ExecutionValidity::Invalid)
        ->and($result->refusal)->toBe(ContractRefusal::InvalidOutput);
});

/** @param  list<StructuredResponse>  $answers */
function storingSchemaProvider(array $answers): PrismFake
{
    LaravelDefaultCache::use();
    app()->instance('prism', new \Prism\Prism\Prism);
    app()->instance(PrismProvider::class, new PrismProvider(['provider' => 'openai', 'model' => 'model-x', 'max_retries' => 1], new AIGenerationCache('array', 120)));

    return Prism::fake($answers);
}

it('keeps a structured answer only when it is complete and fits its schema', function (string $json, FinishReason $ending): void {
    $fake = storingSchemaProvider([schemaModeResponse($json, $ending), schemaModeResponse('{"name":"Bluefin"}')]);
    $params = ['messages' => [['role' => 'user', 'content' => 'Describe']], 'max_tokens' => 50, 'response_schema' => schemaModeSchema()];

    if ($ending === FinishReason::Length) {
        expect(fn () => resolve(PrismProvider::class)->chat($params))->toThrow(AiProviderOutputTruncatedException::class);
    } else {
        expect(resolve(PrismProvider::class)->chat($params)->content)->toBe($json);
    }

    expect(resolve(PrismProvider::class)->chat($params)->content)->toBe('{"name":"Bluefin"}')
        ->and(resolve(PrismProvider::class)->chat($params)->metadata['cache_hit'] ?? null)->toBeTrue();
    $fake->assertCallCount(2);
})->with([
    'cut off at the length limit' => ['{"name":"Blue', FinishReason::Length],
    'filtered' => ['{"name":"Blue"}', FinishReason::ContentFilter],
    'asked for a tool' => ['{"name":"Blue"}', FinishReason::ToolCalls],
    'failed' => ['{"name":"Blue"}', FinishReason::Error],
    'ended some other way' => ['{"name":"Blue"}', FinishReason::Other],
    'ended in an unknown way' => ['{"name":"Blue"}', FinishReason::Unknown],
    'empty' => ['', FinishReason::Stop],
    'broken JSON' => ['{"name":', FinishReason::Stop],
    'a required field is missing' => ['{"title":"Bluefin"}', FinishReason::Stop],
    'a field has the wrong type' => ['{"name":7}', FinishReason::Stop],
]);

it('keeps a site plan that fits the schema Core gives for one', function (): void {
    $fake = storingSchemaProvider([schemaModeResponse($plan = '{"site":{"name":"Bluefin"},"theme":{"key":"default"},"pages":[{"name":"Home","slug":"home","title":"Home","pageType":"page","meta":{}}]}')]);
    $params = ['messages' => [['role' => 'user', 'content' => 'Plan']], 'response_schema' => CapellSiteSpecSchema::toArray()];

    resolve(PrismProvider::class)->chat($params);

    expect(resolve(PrismProvider::class)->chat($params)->content)->toBe($plan);
    $fake->assertCallCount(1);
});
