<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Actions;

use Capell\AIOrchestrator\Actions\Ai\RecordAiGenerationAction;
use Capell\AIOrchestrator\Data\AIOrchestratorRuntimeSettingsData;
use Capell\AIOrchestrator\Data\AiServiceTestData;
use Capell\AIOrchestrator\Enums\AiService;
use Capell\AIOrchestrator\Enums\AiServiceProblem;
use Capell\AIOrchestrator\Exceptions\AIOrchestratorPolicyGuardrailException;
use Capell\AIOrchestrator\Exceptions\AiProviderOutputTruncatedException;
use Capell\AIOrchestrator\Exceptions\AiServiceRefusedException;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Support\Ai\AiModels;
use Capell\AIOrchestrator\Support\Ai\AiRateLimiter;
use Capell\AIOrchestrator\Support\Ai\AiResponse;
use Capell\AIOrchestrator\Support\Ai\PrismProvider;
use Illuminate\Support\Str;
use Lorisleiva\Actions\Concerns\AsFake;
use Lorisleiva\Actions\Concerns\AsObject;
use RuntimeException;
use SensitiveParameter;
use Throwable;

/**
 * Asks an AI service one short question with a key and a model that are not saved yet. Nothing about the site is sent.
 * The question is paid for like any other, so it counts towards the limits and stops at them.
 *
 * @method static AiServiceTestData run(AiService $service, string $key, string $model, int|string|null $personId)
 */
final readonly class TestAiServiceAction
{
    use AsFake;
    use AsObject;

    private const array ANSWER_SHAPE = [
        'type' => 'object',
        'properties' => ['answer' => ['type' => 'string']],
        'required' => ['answer'],
        'additionalProperties' => false,
    ];

    private const int LONGEST_WAIT_SECONDS = 25;

    public function __construct(
        private AIOrchestratorRuntimeSettingsData $settings,
        private AiRateLimiter $rateLimiter,
    ) {}

    public function handle(AiService $service, #[SensitiveParameter] string $key, string $model, int|string|null $personId): AiServiceTestData
    {
        $provider = $this->provider($service, $key, $model);

        if (! $provider->hasCredentials()) {
            return AiServiceTestData::notAsked($this->text('key_missing', $service));
        }

        try {
            $this->rateLimiter->checkLimit((string) $personId, 'service_test');
        } catch (RuntimeException) {
            return AiServiceTestData::notAsked($this->text('too_many_tests', $service));
        }

        try {
            $response = $provider->chat([
                'messages' => [['role' => 'user', 'content' => 'This is a test of the connection. Give the word "ready" as your answer.']],
                'max_tokens' => 200,
                'user_id' => $personId,
                // A service may answer a repeated request from memory, and a second press is a second test.
                'ask_id' => (string) Str::uuid(),
                'response_schema' => self::ANSWER_SHAPE,
                'max_attempts' => 1,
                'keep_answer' => false,
            ]);
        } catch (AiProviderOutputTruncatedException) {
            // It took the key and the model, and wrote more than it was asked for.
            return AiServiceTestData::answered($this->text('answered', $service));
        } catch (AIOrchestratorPolicyGuardrailException $exception) {
            return AiServiceTestData::notAsked($exception->getMessage());
        } catch (AiServiceRefusedException $exception) {
            return AiServiceTestData::refused($exception->problem === AiServiceProblem::KeyRefused ? $this->text('key_refused', $service) : $exception->getMessage());
        } catch (Throwable) {
            return AiServiceTestData::refused($this->text($service->needsKey() ? 'no_answer' : 'no_answer_own_server', $service));
        }

        $this->record($response, $personId);

        return AiServiceTestData::answered($this->text('answered', $service));
    }

    /** The saved key goes only to the service it was saved for. */
    private function provider(AiService $service, #[SensitiveParameter] string $key, string $model): PrismProvider
    {
        $settings = $this->settings->provider;
        $savedFor = is_string($settings['provider'] ?? null) ? AiModels::service($settings['provider']) : null;
        $savedKey = $savedFor === $service->value && is_string($settings['api_key'] ?? null) ? $settings['api_key'] : '';

        return new PrismProvider([
            ...$settings,
            'provider' => $service->value,
            'api_key' => $service->needsKey() ? ($key === '' ? $savedKey : $key) : '',
            'model' => $model === '' ? AiModels::recommended($service->value) : $model,
            // The person waits for this one, and it is short.
            'require_queue_for_web' => false,
            'timeout_seconds' => self::LONGEST_WAIT_SECONDS,
        ]);
    }

    private function text(string $key, AiService $service): string
    {
        return (string) __('capell-ai-orchestrator::connect.' . $key, ['service' => $service->label(), 'maker' => $service->maker(), 'place' => $service->keyPlace()]);
    }

    private function record(AiResponse $response, int|string|null $personId): void
    {
        rescue(static fn (): AIGenerationHistory => RecordAiGenerationAction::run([
            'action' => 'service_test',
            'model' => $response->model,
            'created_by_user_id' => is_numeric($personId) ? (int) $personId : null,
            'prompt_tokens' => $response->metadata['prompt_tokens'] ?? 0,
            'completion_tokens' => $response->metadata['completion_tokens'] ?? 0,
            'total_tokens' => $response->tokensUsed,
            'duration' => $response->duration,
        ]));
    }
}
