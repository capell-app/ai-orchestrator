<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Tests\Fixtures;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Four AI services on a network that is not there. Each refuses what its maker's page says it refuses, and answers in
 * the shape that page shows (read on 29 December 2026; the addresses are in AiModels and ClaudeSchema).
 */
final class AiServicesStandIn
{
    /** @var list<Request> */
    public array $requests = [];

    public function __construct(private readonly string $answer) {}

    public static function answering(string $answer): self
    {
        $services = new self($answer);

        config([
            'prism.providers.openai' => ['url' => 'https://openai.test/v1', 'api_key' => '', 'organization' => null, 'project' => null],
            'prism.providers.anthropic' => ['url' => 'https://anthropic.test/v1', 'api_key' => '', 'version' => '2023-06-01', 'anthropic_beta' => null],
            'prism.providers.gemini' => ['url' => 'https://gemini.test/v1beta/models', 'api_key' => ''],
            'prism.providers.ollama' => ['url' => 'https://ollama.test'],
        ]);
        Http::preventStrayRequests();
        Http::fake(function (Request $request) use ($services): PromiseInterface {
            $services->requests[] = $request;

            return match (parse_url($request->url(), PHP_URL_HOST)) {
                'openai.test' => $services->openAi($request->data()),
                'anthropic.test' => $services->anthropic($request->data()),
                'gemini.test' => $services->gemini($request),
                default => $services->ollama($request->data()),
            };
        });

        return $services;
    }

    /** @param array<array-key, mixed> $data */
    private function openAi(array $data): PromiseInterface
    {
        $model = is_string($data['model'] ?? null) ? $data['model'] : '';

        if (! in_array($model, ['gpt-6.3-astra', 'gpt-6.2-astra', 'gpt-6.2-sol', 'gpt-6-luna', 'gpt-4o'], true)) {
            return Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'model_not_found', 'message' => 'Not found']], 404);
        }

        if ($model !== 'gpt-4o' && (isset($data['temperature']) || isset($data['top_p']))) {
            return Http::response(['error' => ['type' => 'invalid_request_error', 'code' => 'unsupported_parameter', 'message' => 'Unsupported parameter']], 400);
        }

        if (data_get($data, 'text.format.type') === 'json_object' && ! str_contains(json_encode($data['input'], JSON_THROW_ON_ERROR), 'JSON')) {
            return Http::response(['error' => ['type' => 'invalid_request_error', 'message' => 'The word JSON is missing']], 400);
        }

        return Http::response([
            'id' => 'resp-1', 'model' => $model, 'status' => 'completed',
            'output' => [
                ['type' => 'reasoning', 'id' => 'rs-1', 'summary' => []],
                ['type' => 'message', 'status' => 'completed', 'content' => [['type' => 'output_text', 'text' => $this->answer]]],
            ],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
        ]);
    }

    /** @param array<array-key, mixed> $data */
    private function anthropic(array $data): PromiseInterface
    {
        $model = is_string($data['model'] ?? null) ? $data['model'] : '';
        $older = ['claude-opus-4-6', 'claude-haiku-4-5'];

        if (! in_array($model, [...$older, 'claude-opus-4-7', 'claude-sonnet-5-6', 'claude-opus-5-6', 'claude-haiku-5-5'], true)) {
            return Http::response(['type' => 'error', 'error' => ['type' => 'not_found_error', 'message' => 'model: ' . $model]], 404);
        }

        $schema = data_get($data, 'output_config.format.schema');
        $refused = match (true) {
            ! in_array($model, $older, true) && ! in_array($data['temperature'] ?? 1, [1, 1.0], true) => 'temperature',
            is_array($schema) && $this->claudeRefuses($schema) => 'output_config.format.schema',
            data_get($data, 'messages.' . (count((array) ($data['messages'] ?? [])) - 1) . '.role') === 'assistant' => 'prefill',
            default => null,
        };

        if ($refused !== null) {
            return Http::response(['type' => 'error', 'error' => ['type' => 'invalid_request_error', 'message' => $refused]], 400);
        }

        return Http::response([
            'id' => 'msg-1', 'type' => 'message', 'role' => 'assistant', 'model' => $model, 'stop_reason' => 'end_turn',
            'content' => [['type' => 'thinking', 'thinking' => '', 'signature' => 'x'], ['type' => 'text', 'text' => $this->answer]],
            'usage' => ['input_tokens' => 1000, 'output_tokens' => 200],
        ]);
    }

    private function gemini(Request $request): PromiseInterface
    {
        $model = Str::between($request->url(), '/models/', ':generateContent');

        if (! in_array($model, ['gemini-helium', 'gemini-3.8-flash'], true)) {
            return Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'message' => $model . ' is not found']], 404);
        }

        // Google's page names neither of these fields for generateContent any more.
        if (data_get($request->data(), 'generationConfig.response_schema') !== null || data_get($request->data(), 'generationConfig.responseSchema') !== null) {
            return Http::response(['error' => ['code' => 400, 'status' => 'INVALID_ARGUMENT', 'message' => 'Unknown name']], 400);
        }

        return Http::response([
            'responseId' => 'gen-1', 'modelVersion' => $model,
            'candidates' => [['finishReason' => 'STOP', 'content' => ['role' => 'model', 'parts' => [['text' => $this->answer]]]]],
            'usageMetadata' => ['promptTokenCount' => 1000, 'candidatesTokenCount' => 200],
        ]);
    }

    /** @param array<array-key, mixed> $data */
    private function ollama(array $data): PromiseInterface
    {
        return ($data['model'] ?? null) === 'gemma4'
            ? Http::response(['model' => 'gemma4', 'message' => ['role' => 'assistant', 'content' => $this->answer], 'done' => true, 'done_reason' => 'stop', 'prompt_eval_count' => 1000, 'eval_count' => 200])
            : Http::response(['error' => 'model not found'], 404);
    }

    /** @param array<array-key, mixed> $schema */
    private function claudeRefuses(array $schema): bool
    {
        if (array_intersect(array_keys($schema), ['oneOf', 'not', 'minimum', 'maximum', 'multipleOf', 'maxItems', 'uniqueItems', 'nullable']) !== []
            || (($schema['type'] ?? null) === 'object' && ($schema['additionalProperties'] ?? null) !== false)) {
            return true;
        }

        $inner = [...array_values((array) ($schema['properties'] ?? [])), $schema['items'] ?? null];

        return array_any($inner, fn (mixed $part): bool => is_array($part) && $this->claudeRefuses($part));
    }
}
