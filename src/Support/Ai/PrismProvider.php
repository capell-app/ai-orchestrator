<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Support\Ai;

use Capell\AIOrchestrator\Actions\Ai\AssertProviderCallAllowedAction;
use Capell\AIOrchestrator\Actions\Ai\RecordAiGenerationAction;
use Capell\AIOrchestrator\Contracts\ProviderOutputValidator;
use Capell\AIOrchestrator\Data\Ai\MeasuredUsageData;
use Capell\AIOrchestrator\Data\Ai\ProviderAttemptEvidenceData;
use Capell\AIOrchestrator\Data\Ai\ProviderCallAuthorizationData;
use Capell\AIOrchestrator\Data\Ai\ProviderExecutionResultData;
use Capell\AIOrchestrator\Data\Ai\ValidatedProviderOutputData;
use Capell\AIOrchestrator\Enums\Ai\ContractRefusal;
use Capell\AIOrchestrator\Enums\Ai\ExecutionValidity;
use Capell\AIOrchestrator\Enums\Ai\ManagedProviderClaimStatus;
use Capell\AIOrchestrator\Enums\Ai\ProviderAttemptOutcome;
use Capell\AIOrchestrator\Enums\Ai\RetryClassification;
use Capell\AIOrchestrator\Enums\AiServiceProblem;
use Capell\AIOrchestrator\Exceptions\AiContractRefusedException;
use Capell\AIOrchestrator\Exceptions\AiPromptTooLongException;
use Capell\AIOrchestrator\Exceptions\AiProviderOutputTruncatedException;
use Capell\AIOrchestrator\Exceptions\AiServiceRefusedException;
use Capell\AIOrchestrator\Exceptions\ManagedProviderDispatchInterruptedException;
use Capell\AIOrchestrator\Exceptions\ManagedProviderPersistenceException;
use Capell\AIOrchestrator\Exceptions\ManagedProviderResultCommittedException;
use Capell\AIOrchestrator\Exceptions\OpenAICircuitBreakerOpenException;
use Capell\AIOrchestrator\Models\AIGenerationHistory;
use Capell\AIOrchestrator\Support\Ai\Redaction\PromptRedactor;
use Capell\AIOrchestrator\Support\Ai\Redaction\RegexPromptRedactor;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\HttpClientException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use JsonException;
use LogicException;
use Opis\JsonSchema\CompliantValidator;
use Opis\JsonSchema\Exceptions\SchemaException;
use Prism\Prism\Enums\FinishReason;
use Prism\Prism\Enums\Provider;
use Prism\Prism\Exceptions\PrismException;
use Prism\Prism\Exceptions\PrismProviderOverloadedException;
use Prism\Prism\Exceptions\PrismRateLimitedException;
use Prism\Prism\Exceptions\PrismServerException;
use Prism\Prism\Exceptions\PrismStructuredDecodingException;
use Prism\Prism\Facades\Prism;
use Prism\Prism\Schema\RawSchema;
use Prism\Prism\Structured\PendingRequest as StructuredPendingRequest;
use Prism\Prism\Structured\Response as PrismStructuredResponse;
use Prism\Prism\Text\Response as PrismTextResponse;
use Throwable;

class PrismProvider
{
    private const string CIRCUIT_BREAKER_KEY_PREFIX = 'ai_circuit_breaker_state';

    private const int FAILURE_THRESHOLD = 5;

    private const int CIRCUIT_TIMEOUT = 300;

    private const string MANAGED_USAGE_ACTION = 'managed_generation';

    private const string CUT_OFF_USAGE_ACTION = 'cut_off_generation';

    private const string LOST_USAGE_ACTION = 'lost_generation';

    /** Added to the length of an answer for a model that thinks first, or it may think until nothing is left to answer with. */
    private const int ROOM_FOR_THINKING = 4_000;

    protected int $maxRetries;

    protected int $retryDelay;

    /**
     * @param  array<array-key, mixed>  $config
     */
    public function __construct(
        protected array $config = [],
        private readonly ?AIGenerationCache $generationCache = null,
        private readonly ?ManagedProviderCallRepository $managedCalls = null,
        private readonly ?Closure $clock = null,
        private readonly ?PromptRedactor $redactor = null,
    ) {
        $this->maxRetries = max(1, $this->intConfig('max_retries', 3));
        $this->retryDelay = max(0, $this->intConfig('retry_delay_ms', 1000));
    }

    /** What a person may read about any failure: never the words of a service, which can repeat the request. */
    public static function wordsFor(Throwable $exception): string
    {
        for ($cause = $exception; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if (self::isFromService($cause) && str_contains($exception->getMessage(), $cause->getMessage())) {
                return (string) __('capell-ai-orchestrator::package.service_problem_other');
            }
        }

        return $exception->getMessage();
    }

    /**
     * @param  array<array-key, mixed>  $input
     */
    public function execute(array $input): mixed
    {
        return $this->chat($input);
    }

    /**
     * A complete answer is stored, and the same request gets it again. Pass `ask_id`, new for each time a person
     * asks, to be given a new answer instead: only a retry with that same id is answered from the store. With
     * `keep_answer` set to false nothing is stored, and `max_attempts` asks fewer times than the configuration allows.
     *
     * @param  array<array-key, mixed>  $params
     */
    public function chat(array $params): AiResponse
    {
        return $this->dispatchChat($params);
    }

    /**
     * Execute one managed provider call against a caller-issued authorization.
     *
     * @param  array<array-key, mixed>  $params
     */
    public function authorizedChat(
        ProviderCallAuthorizationData $authorization,
        string $operationIdentity,
        string $stageIdentity,
        int $fencingToken,
        string $validatedOutputIdentity,
        ProviderOutputValidator $outputValidator,
        array $params,
    ): ProviderExecutionResultData {
        try {
            $authorization->assertUsable($operationIdentity, $stageIdentity, $fencingToken, $this->now());

            if (! $this->matchesManagedRequestDigest($authorization->requestDigest, $params)) {
                throw new AiContractRefusedException(ContractRefusal::IdentityMismatch, 'The provider request does not match the authorized request digest.');
            }

            if ($authorization->validatedOutputIdentity !== $validatedOutputIdentity
                || $authorization->validatorPolicyIdentity !== $outputValidator->policyIdentity()
                || ! hash_equals($authorization->validatorPolicyDigest, $outputValidator->policyDigest())) {
                throw new AiContractRefusedException(ContractRefusal::IdentityMismatch, 'The validated output or validator policy does not match the authorization.');
            }

            $maxTokens = isset($params['max_tokens']) ? $this->intFrom($params['max_tokens']) : $this->intConfig('max_tokens', 512);
            if ($maxTokens > $authorization->allowance->outputTokens) {
                throw new AiContractRefusedException(ContractRefusal::AllowanceExceeded, 'The requested output-token maximum exceeds the authorization.');
            }

            if ((int) ceil(OutboundPrompt::fromMessages($params['messages'] ?? [])->length() / 4) > $authorization->allowance->inputTokens) {
                throw new AiContractRefusedException(ContractRefusal::AllowanceExceeded, 'The conservative input-token estimate exceeds the authorization.');
            }
        } catch (AiContractRefusedException $aiContractRefusedException) {
            return ProviderExecutionResultData::refused($authorization->providerCallIdempotencyKey, $aiContractRefusedException->refusal, $this->errorCode($aiContractRefusedException));
        }

        $repository = $this->managedCalls ?? resolve(ManagedProviderCallRepository::class);
        $claim = $repository->claim($authorization, $this->now(), $this->managedLeaseSeconds(), max(3600, $this->intConfig('managed_recovery_seconds', 2_592_000)));
        if ($claim->status === ManagedProviderClaimStatus::Replayed && $claim->replayedResult !== null) {
            $result = $claim->replayedResult;

            return new ProviderExecutionResultData($result->providerCallIdentity, $result->validity, $result->validatedOutputIdentity, $result->validatedOutputDigest, $result->retryClassification, $result->refusal, $result->errorCode, $result->usage, $result->output, true, $result->attempts);
        }

        if ($claim->status !== ManagedProviderClaimStatus::Acquired || $claim->leaseToken === null) {
            $refusal = match ($claim->status) {
                ManagedProviderClaimStatus::InProgress => ContractRefusal::InProgress,
                ManagedProviderClaimStatus::RecoveryExpired => ContractRefusal::RecoveryExpired,
                default => ContractRefusal::IdentityMismatch,
            };
            $retry = $claim->status === ManagedProviderClaimStatus::InProgress ? RetryClassification::Retryable : RetryClassification::Terminal;

            return ProviderExecutionResultData::refused($authorization->providerCallIdempotencyKey, $refusal, $refusal->value, $retry);
        }

        return $this->dispatchManagedChat($authorization, $operationIdentity, $stageIdentity, $fencingToken, $validatedOutputIdentity, $outputValidator, $params, $claim->leaseToken, $claim->attempts, $repository);
    }

    /** @param array<array-key, mixed> $params */
    public function managedRequestDigest(array $params): string
    {
        $prompt = $this->outboundPrompt($params);
        $identity = [
            'max_tokens' => isset($params['max_tokens']) ? $this->intFrom($params['max_tokens']) : $this->intConfig('max_tokens', 512),
            'model' => $this->model($params['model'] ?? null),
            'provider' => $this->scalarString($this->config['provider'] ?? 'openai'),
            'site_id' => $this->positiveIntOrNull($params['site_id'] ?? null),
            'system_prompt' => $prompt->system,
            'temperature' => isset($params['temperature']) ? $this->floatFrom($params['temperature']) : 0.7,
            'user_prompt' => $prompt->user,
            // Two inputs that differ only in masked values must not share an authorisation.
            'redaction' => $prompt->redactionDigest(),
        ];
        // Added only to a conversation, so digests issued for a single prompt stay valid.
        if ($prompt->conversation !== []) {
            $identity['conversation'] = $prompt->conversation;
        }

        $userId = $this->providerCallUserId($params);
        if ($userId !== null) {
            $identity['user_id'] = $userId;
        }

        // Added only in schema mode, so digests issued before schema mode existed stay valid.
        $schema = $this->responseSchema($params);
        if ($schema !== null) {
            $identity['response_schema'] = $this->schemaDigest($schema);
        }

        return hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    public function isAvailable(): bool
    {
        return ! $this->isCircuitOpen();
    }

    /**
     * Whether the configured Prism provider has what it needs to be called: an API key (saved in
     * AI settings, or in the host's Prism configuration), or for a keyless provider such as Ollama, a URL.
     */
    public function hasCredentials(): bool
    {
        $provider = strtolower($this->scalarString($this->config['provider'] ?? 'openai'));
        $settings = config('prism.providers.' . $provider);

        if (! is_array($settings)) {
            return false;
        }

        $field = array_key_exists('api_key', $settings) ? 'api_key' : 'url';

        if ($field === 'api_key' && $this->providerConfigFor($provider) !== []) {
            return true;
        }

        return is_string($settings[$field] ?? null) && trim($settings[$field]) !== '';
    }

    /**
     * Whether a provider call may run in the current process. Web requests are refused when
     * the host requires provider calls to be queued, so callers must not offer them there.
     */
    public function canCallInThisContext(): bool
    {
        return ($this->config['require_queue_for_web'] ?? false) !== true || app()->runningInConsole();
    }

    /** Whether email addresses and phone numbers are hidden from the provider in what is sent for this site. */
    public function hidesContactDetails(?int $siteId): bool
    {
        return $this->shouldRedact(['site_id' => $siteId]);
    }

    /** The model a request goes to: the one asked for, else the one chosen in the AI settings, else the recommended one. */
    public function model(mixed $wanted = null): string
    {
        $allowed = $this->config['allowed_models'] ?? [];

        return AiModels::choose(
            $this->scalarString($this->config['provider'] ?? 'openai'),
            is_array($allowed) ? array_values(array_filter($allowed, is_string(...))) : [],
            $wanted,
            $this->config['model'] ?? null,
        );
    }

    /** The name of the service that text is sent to, as people know it. */
    public function serviceName(?string $providerName = null): string
    {
        return match ($this->resolveProvider($providerName ?? $this->scalarString($this->config['provider'] ?? 'openai'))) {
            Provider::Anthropic => 'Anthropic',
            Provider::Gemini => 'Google Gemini',
            Provider::Ollama => 'Ollama',
            default => 'OpenAI',
        };
    }

    /** Whether a call failed because the service does not accept the API key. */
    public function refusedTheKey(Throwable $exception): bool
    {
        return ($exception instanceof AiServiceRefusedException ? $exception->problem : $this->problemBehind($exception)) === AiServiceProblem::KeyRefused;
    }

    /** Some services repeat the key in what they refuse, and that text is logged. */
    public function withoutKey(string $text): string
    {
        $key = $this->providerConfigFor($this->scalarString($this->config['provider'] ?? 'openai'))['api_key'] ?? null;

        return is_string($key) && $key !== '' ? str_replace($key, '[API key]', $text) : $text;
    }

    public function handles(): string
    {
        return 'prism_provider';
    }

    public function resetCircuitBreaker(?string $model = null): void
    {
        Cache::forget($this->circuitBreakerKey($model));
    }

    public function circuitBreakerKey(?string $model = null): string
    {
        $providerName = $this->scalarString($this->config['provider'] ?? 'openai');
        $modelName = $model ?? $this->model();

        return self::CIRCUIT_BREAKER_KEY_PREFIX . ':' . strtolower($providerName) . ':' . strtolower($modelName);
    }

    /**
     * The Prism provider configuration for a call to the named provider: the API key saved in AI
     * settings, which takes the place of the host's Prism configuration key, when that provider is
     * the one chosen in AI settings. Other callers of Prism (image generation, say) pass it too.
     *
     * @return array<string, string>
     */
    public function providerConfigFor(string $providerName): array
    {
        $key = $this->config['api_key'] ?? null;
        $saved = $this->scalarString($this->config['provider'] ?? 'openai');

        if (! is_string($key) || trim($key) === '' || $this->resolveProvider($providerName) !== $this->resolveProvider($saved)) {
            return [];
        }

        return ['api_key' => $key];
    }

    /**
     * The failure of a service in our own words, which may be shown and stored. The service's words go to the log, without
     * a key and without what was asked. The exception they came in is left out, because a queue writes it down as it is.
     * Any other failure stays as it is.
     *
     * @param  string  $asked  Everything that was sent.
     * @param  RequestException|null  $refusal  What the service answered. Prism leaves it out of some exceptions.
     */
    public function explained(Throwable $exception, string $model, string $asked, ?RequestException $refusal = null, ?string $providerName = null): Throwable
    {
        $problem = $this->problemBehind($refusal ?? $exception) ?? (self::isFromService($exception) ? AiServiceProblem::Other : null);

        if (! $problem instanceof AiServiceProblem) {
            return $exception;
        }

        $providerName ??= $this->scalarString($this->config['provider'] ?? 'openai');
        $message = data_get($refusal?->response->json(), 'error.message');
        $keys = [...$this->providerConfigFor($providerName), config(sprintf('prism.providers.%s.api_key', $this->resolveProvider($providerName)->value))];

        Log::warning('AI service gave no answer', [
            'provider' => $providerName,
            'model' => $model,
            'problem' => $problem->value,
            'status' => $refusal?->response->status(),
            // A decoding error holds the whole answer.
            'words' => $exception instanceof PrismStructuredDecodingException
                ? $exception::class
                : ServiceWords::forLog(is_string($message) ? $message : $exception->getMessage(), $asked, array_values(array_filter($keys, is_string(...)))),
        ]);

        return new AiServiceRefusedException($problem, $this->serviceName($providerName), $model);
    }

    protected function resolveProvider(string $name): Provider
    {
        return match (strtolower($name)) {
            'anthropic' => Provider::Anthropic,
            'gemini', 'google' => Provider::Gemini,
            'ollama' => Provider::Ollama,
            default => Provider::OpenAI,
        };
    }

    protected function isCircuitOpen(?string $model = null): bool
    {
        return $this->currentFailures($model) >= self::FAILURE_THRESHOLD;
    }

    protected function recordFailure(?string $model = null): void
    {
        Cache::put($this->circuitBreakerKey($model), ['failures' => $this->currentFailures($model) + 1], self::CIRCUIT_TIMEOUT);
    }

    protected function isRetryable(Throwable $exception): bool
    {
        $currentException = $exception;

        do {
            if ($currentException instanceof ConnectionException
                || $currentException instanceof PrismRateLimitedException
                || $currentException instanceof PrismProviderOverloadedException) {
                return true;
            }

            $statusCode = match (true) {
                $currentException instanceof RequestException => $currentException->response->status(),
                $currentException instanceof PrismException => $currentException->getCode(),
                default => 0,
            };

            if (in_array($statusCode, [408, 409, 425, 429], true) || (is_int($statusCode) && $statusCode >= 500 && $statusCode <= 599)) {
                return true;
            }

            $currentException = $currentException->getPrevious();
        } while ($currentException instanceof Throwable);

        return false;
    }

    private static function isFromService(Throwable $exception): bool
    {
        return $exception instanceof PrismException || $exception instanceof PrismServerException || $exception instanceof HttpClientException;
    }

    /** What the service answered is somewhere behind the exception that Prism throws. */
    private function problemBehind(Throwable $exception): ?AiServiceProblem
    {
        for ($cause = $exception; $cause instanceof Throwable; $cause = $cause->getPrevious()) {
            if ($cause instanceof RequestException) {
                return AiServiceProblem::fromAnswer($cause->response->status(), $cause->response->json(), $cause->response->body());
            }
        }

        return null;
    }

    /** @param array<array-key, mixed> $params */
    private function matchesManagedRequestDigest(string $digest, array $params): bool
    {
        if (hash_equals($digest, $this->managedRequestDigest($params))) {
            return true;
        }

        if ($this->providerCallUserId($params) === null) {
            return false;
        }

        // Existing authorisations without an actor remain valid when the caller adds one.
        unset($params['user_id']);

        return hash_equals($digest, $this->managedRequestDigest($params));
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @param  list<ProviderAttemptEvidenceData>  $attempts
     */
    private function dispatchManagedChat(
        ProviderCallAuthorizationData $authorization,
        string $operationIdentity,
        string $stageIdentity,
        int $fencingToken,
        string $validatedOutputIdentity,
        ProviderOutputValidator $outputValidator,
        array $params,
        string $leaseToken,
        array $attempts,
        ManagedProviderCallRepository $repository,
    ): ProviderExecutionResultData {
        $prompt = $this->outboundPrompt($params);
        $model = $this->model($params['model'] ?? null);
        $this->assertModelAllowed($model);
        $providerName = $this->scalarString($this->config['provider'] ?? 'openai');
        $maxTokens = isset($params['max_tokens']) ? $this->intFrom($params['max_tokens']) : $this->intConfig('max_tokens', 512);
        $temperature = isset($params['temperature']) ? $this->floatFrom($params['temperature']) : 0.7;
        $responseSchema = $this->responseSchema($params);
        $maximumAttempts = min($this->maxRetries, $authorization->allowance->requestCount);
        $leaseSeconds = $this->managedLeaseSeconds();
        $recoverySeconds = max(3600, $this->intConfig('managed_recovery_seconds', 2_592_000));

        $lastAttempt = $attempts === [] ? null : $attempts[array_key_last($attempts)];
        if ($lastAttempt !== null && ($lastAttempt->outcome !== ProviderAttemptOutcome::FailedBeforeUsage || $lastAttempt->retryClassification !== RetryClassification::Retryable)) {
            if ($lastAttempt->outcome === ProviderAttemptOutcome::HandoffStarted) {
                $lastAttempt = new ProviderAttemptEvidenceData($authorization->providerCallIdempotencyKey, $lastAttempt->attempt, ProviderAttemptOutcome::OutcomeUnknown, RetryClassification::Terminal, null, ContractRefusal::ProviderOutcomeUnknown->value);
                $attempts = $this->replaceLastAttempt($attempts, $lastAttempt);
                $this->resolveManagedAttempt($repository, $authorization, $leaseToken, $lastAttempt, $leaseSeconds);
            }

            return $this->persistManagedResult($repository, $authorization, $leaseToken, ProviderExecutionResultData::failed($authorization->providerCallIdempotencyKey, ContractRefusal::ProviderOutcomeUnknown->value, $this->managedPostHandoffRetryClassification(), $attempts, ContractRefusal::ProviderOutcomeUnknown), $recoverySeconds);
        }

        for ($attemptNumber = count($attempts) + 1; $attemptNumber <= $maximumAttempts; $attemptNumber++) {
            $guardPassed = false;

            try {
                AssertProviderCallAllowedAction::run($model, $this->providerCallUserId($params));
                $guardPassed = true;
                $authorization->assertUsable($operationIdentity, $stageIdentity, $fencingToken, $this->now());

                $handoff = new ProviderAttemptEvidenceData($authorization->providerCallIdempotencyKey, $attemptNumber, ProviderAttemptOutcome::HandoffStarted, RetryClassification::NotApplicable, null, null);
                $repository->appendAttempt($authorization, $leaseToken, $handoff, $this->now(), $leaseSeconds);
                $attempts[] = $handoff;

                $afterDispatch = $this->config['after_managed_dispatch'] ?? null;
                if (is_callable($afterDispatch)) {
                    try {
                        $afterDispatch($handoff);
                    } catch (Throwable $exception) {
                        throw new ManagedProviderDispatchInterruptedException($exception);
                    }
                }

                $response = $this->sendPrism($providerName, $model, $prompt, $maxTokens, $temperature, $authorization->providerHeaderIdentity()->value, $responseSchema, hasRoomToThink: false);
                $usageValue = $this->usageFromResponse($response);
                if ($usageValue === null) {
                    $attemptEvidence = new ProviderAttemptEvidenceData($authorization->providerCallIdempotencyKey, $attemptNumber, ProviderAttemptOutcome::InvalidUsage, RetryClassification::Terminal, null, ContractRefusal::MissingUsage->value);
                    $attempts = $this->replaceLastAttempt($attempts, $attemptEvidence);
                    $this->resolveManagedAttempt($repository, $authorization, $leaseToken, $attemptEvidence, $leaseSeconds);

                    return $this->persistManagedResult($repository, $authorization, $leaseToken, new ProviderExecutionResultData($authorization->providerCallIdempotencyKey, ExecutionValidity::Invalid, null, null, RetryClassification::Terminal, ContractRefusal::MissingUsage, ContractRefusal::MissingUsage->value, null, null, false, $attempts), $recoverySeconds);
                }

                $usage = new MeasuredUsageData($authorization->providerCallIdempotencyKey, 1, $this->promptTokens($usageValue), $this->completionTokens($usageValue), $providerName, $model, $this->prismRunIdentity($response), 'prism', true);
                $attemptEvidence = new ProviderAttemptEvidenceData($authorization->providerCallIdempotencyKey, $attemptNumber, ProviderAttemptOutcome::Reported, RetryClassification::NotApplicable, $usage, null);
                $attempts = $this->replaceLastAttempt($attempts, $attemptEvidence);
                $this->resolveManagedAttempt($repository, $authorization, $leaseToken, $attemptEvidence, $leaseSeconds);
                $this->recordUsage(self::MANAGED_USAGE_ACTION, $usage->modelIdentity, $usage->inputTokens, $usage->outputTokens, $params);

                try {
                    $usage->assertWithin($authorization);
                } catch (AiContractRefusedException $exception) {
                    return $this->persistManagedResult($repository, $authorization, $leaseToken, ProviderExecutionResultData::refused($authorization->providerCallIdempotencyKey, $exception->refusal, $this->errorCode($exception), RetryClassification::Terminal, $attempts), $recoverySeconds);
                }

                if ($responseSchema !== null && $response->finishReason === FinishReason::Length) {
                    return $this->persistManagedResult($repository, $authorization, $leaseToken, new ProviderExecutionResultData($authorization->providerCallIdempotencyKey, ExecutionValidity::Invalid, null, null, RetryClassification::Terminal, ContractRefusal::OutputTruncated, ContractRefusal::OutputTruncated->value, null, null, false, $attempts), $recoverySeconds);
                }

                try {
                    $validatedOutput = $outputValidator->validate($validatedOutputIdentity, $prompt->restore($response->text));
                } catch (Throwable) {
                    return $this->persistManagedResult($repository, $authorization, $leaseToken, new ProviderExecutionResultData($authorization->providerCallIdempotencyKey, ExecutionValidity::Invalid, null, null, RetryClassification::Terminal, ContractRefusal::InvalidOutput, ContractRefusal::InvalidOutput->value, null, null, false, $attempts), $recoverySeconds);
                }

                if (! $validatedOutput instanceof ValidatedProviderOutputData || $validatedOutput->identity !== $validatedOutputIdentity) {
                    return $this->persistManagedResult($repository, $authorization, $leaseToken, new ProviderExecutionResultData($authorization->providerCallIdempotencyKey, ExecutionValidity::Invalid, null, null, RetryClassification::Terminal, ContractRefusal::InvalidOutput, ContractRefusal::InvalidOutput->value, null, null, false, $attempts), $recoverySeconds);
                }

                return $this->persistManagedResult($repository, $authorization, $leaseToken, ProviderExecutionResultData::fromValidatedOutput($authorization->providerCallIdempotencyKey, $validatedOutput, $usage, $attempts), $recoverySeconds);
            } catch (Throwable $exception) {
                if (count($attempts) < $attemptNumber) {
                    if ($guardPassed && $exception instanceof AiContractRefusedException) {
                        return $this->persistManagedResult($repository, $authorization, $leaseToken, ProviderExecutionResultData::refused($authorization->providerCallIdempotencyKey, $exception->refusal, $this->errorCode($exception), RetryClassification::Terminal, $attempts), $recoverySeconds);
                    }

                    try {
                        $repository->dropLease($authorization, $leaseToken);
                    } catch (Throwable $releaseFailure) {
                        report(new ManagedProviderPersistenceException($releaseFailure));
                    }

                    throw $exception;
                }

                if ($exception instanceof ManagedProviderResultCommittedException || $exception instanceof ManagedProviderDispatchInterruptedException || $exception instanceof ManagedProviderPersistenceException) {
                    throw $exception;
                }

                if ($this->isCutOff($exception)) {
                    $this->recordUsage(self::MANAGED_USAGE_ACTION, $model, $this->estimatedPromptTokens($prompt, $responseSchema), $maxTokens, $params, $this->cutOffDetails());
                } elseif ($this->isChargedWithoutAnswer($exception)) {
                    $this->recordUsage(self::MANAGED_USAGE_ACTION, $model, $this->estimatedPromptTokens($prompt, $responseSchema), $maxTokens, $params, ['failed' => true]);
                }

                $attemptEvidence = new ProviderAttemptEvidenceData($authorization->providerCallIdempotencyKey, $attemptNumber, ProviderAttemptOutcome::OutcomeUnknown, RetryClassification::Terminal, null, $this->errorCode($exception));
                $attempts = $this->replaceLastAttempt($attempts, $attemptEvidence);
                $this->resolveManagedAttempt($repository, $authorization, $leaseToken, $attemptEvidence, $leaseSeconds);

                // The caller gets no more than a code, so the log is the only place that says why.
                $this->explained($exception, $model, $prompt->text());

                $refusal = $this->managedPostHandoffFailure();

                return $this->persistManagedResult($repository, $authorization, $leaseToken, ProviderExecutionResultData::failed($authorization->providerCallIdempotencyKey, $refusal->value, $this->managedPostHandoffRetryClassification(), $attempts, $refusal), $recoverySeconds);
            }
        }

        return $this->persistManagedResult($repository, $authorization, $leaseToken, ProviderExecutionResultData::failed($authorization->providerCallIdempotencyKey, ContractRefusal::RetryExhausted->value, RetryClassification::Retryable, $attempts, ContractRefusal::RetryExhausted), $recoverySeconds);
    }

    /**
     * Adds a call's tokens to the generation history, which usage limits and reports total up. A managed call is
     * recorded as soon as the provider reports its tokens, because rejected output has used them too. Callers of
     * authorizedChat() must not record the same call again.
     *
     * @param  array<array-key, mixed>  $params
     * @param  array<string, mixed>  $details
     */
    private function recordUsage(string $action, string $model, int $promptTokens, int $completionTokens, array $params, array $details = []): void
    {
        // The provider has already answered, so a failed write is reported rather than thrown.
        rescue(fn (): AIGenerationHistory => RecordAiGenerationAction::run([
            'action' => $action,
            'model' => $model,
            'site_id' => $this->positiveIntOrNull($params['site_id'] ?? null),
            'created_by_user_id' => $this->positiveIntOrNull($this->providerCallUserId($params)),
            'prompt_tokens' => $promptTokens,
            'completion_tokens' => $completionTokens,
            'total_tokens' => $promptTokens + $completionTokens,
            ...$details,
        ]));
    }

    /**
     * Prism throws for an answer from OpenAI that reached the length limit, and for a structured one from a Gemini model
     * that used up its tokens thinking. It gives every other cut-off answer back. Nothing but the message tells these
     * exceptions apart.
     */
    private function isCutOff(Throwable $exception): bool
    {
        return $exception instanceof PrismException
            && Str::contains($exception->getMessage(), ['max tokens exceeded', 'Gemini hit token limit']);
    }

    /**
     * Whether the provider worked on the request although no answer can be used: it wrote broken JSON, refused, was
     * stopped by its own filter, or took longer than we wait. A connection that never came about is free.
     */
    private function isChargedWithoutAnswer(Throwable $exception): bool
    {
        return $exception instanceof PrismStructuredDecodingException
            || ($exception instanceof PrismException && Str::contains($exception->getMessage(), ['OpenAI Refusal:', 'unhandled finish reason', 'unknown finish reason']))
            || ($exception instanceof ConnectionException && Str::contains($exception->getMessage(), 'Operation timed out'));
    }

    /**
     * About four characters to a token. The answer needs no estimate: it was charged up to the limit it reached.
     *
     * @param  array<string, mixed>|null  $responseSchema
     */
    private function estimatedPromptTokens(OutboundPrompt $prompt, ?array $responseSchema): int
    {
        $schemaLength = $responseSchema === null ? 0 : mb_strlen(json_encode($responseSchema, JSON_THROW_ON_ERROR));

        return (int) ceil(($prompt->length() + $schemaLength) / 4);
    }

    /** @return array{failed: true, error_message: string} */
    private function cutOffDetails(): array
    {
        return ['failed' => true, 'error_message' => (string) __('capell-ai-orchestrator::package.answer_cut_off')];
    }

    private function persistManagedResult(ManagedProviderCallRepository $repository, ProviderCallAuthorizationData $authorization, string $leaseToken, ProviderExecutionResultData $result, int $recoverySeconds): ProviderExecutionResultData
    {
        try {
            $beforeComplete = $this->config['before_managed_complete'] ?? null;
            if (is_callable($beforeComplete)) {
                $beforeComplete($result);
            }

            $repository->complete($authorization, $leaseToken, $result, $this->now(), $recoverySeconds);
        } catch (Throwable $throwable) {
            throw new ManagedProviderPersistenceException($throwable);
        }

        $afterCommit = $this->config['after_managed_commit'] ?? null;
        if (is_callable($afterCommit)) {
            try {
                $afterCommit($result);
            } catch (Throwable $exception) {
                throw new ManagedProviderResultCommittedException($exception);
            }
        }

        return $result;
    }

    private function errorCode(Throwable $exception): string
    {
        return str_replace('\\', '.', $exception::class);
    }

    /**
     * @param  list<ProviderAttemptEvidenceData>  $attempts
     * @return list<ProviderAttemptEvidenceData>
     */
    private function replaceLastAttempt(array $attempts, ProviderAttemptEvidenceData $replacement): array
    {
        array_pop($attempts);
        $attempts[] = $replacement;

        return $attempts;
    }

    private function now(): CarbonImmutable
    {
        $now = $this->clock instanceof Closure ? ($this->clock)() : CarbonImmutable::now();
        if (! $now instanceof CarbonImmutable) {
            throw new LogicException('Managed provider clock must return CarbonImmutable.');
        }

        return $now;
    }

    private function managedLeaseSeconds(): int
    {
        $physicalTimeout = max(1, $this->intConfig('timeout_seconds', 30));
        $persistenceMargin = max(5, $this->intConfig('managed_persistence_margin_seconds', 15));

        return max($physicalTimeout + $persistenceMargin, $this->intConfig('managed_lease_seconds', 120));
    }

    private function managedPostHandoffFailure(): ContractRefusal
    {
        return ContractRefusal::ProviderOutcomeUnknown;
    }

    private function managedPostHandoffRetryClassification(): RetryClassification
    {
        return RetryClassification::Terminal;
    }

    private function resolveManagedAttempt(ManagedProviderCallRepository $repository, ProviderCallAuthorizationData $authorization, string $leaseToken, ProviderAttemptEvidenceData $attempt, int $leaseSeconds): void
    {
        try {
            $repository->resolveAttempt($authorization, $leaseToken, $attempt, $this->now(), $leaseSeconds);
        } catch (Throwable $throwable) {
            throw new ManagedProviderPersistenceException($throwable);
        }
    }

    /** @param array<array-key, mixed> $params */
    private function dispatchChat(array $params): AiResponse
    {
        if (! $this->canCallInThisContext()) {
            throw new LogicException('AI provider calls must be executed by a queued worker.');
        }

        $prompt = $this->outboundPrompt($params);

        $model = $this->model($params['model'] ?? null);
        $this->assertModelAllowed($model);
        $providerName = $this->scalarString($this->config['provider'] ?? 'openai');
        $maxTokens = isset($params['max_tokens']) ? $this->intFrom($params['max_tokens']) : $this->intConfig('max_tokens', 512);
        $temperature = isset($params['temperature']) ? $this->floatFrom($params['temperature']) : 0.7;
        $siteId = $this->positiveIntOrNull($params['site_id'] ?? null);

        $longestAnswer = $maxTokens + (AiModels::mayThinkFirst($providerName, $model) ? self::ROOM_FOR_THINKING : 0);

        $requestIdentity = [
            'provider' => $providerName,
            'model' => $model,
            'system_prompt' => $prompt->system,
            'user_prompt' => $prompt->user,
            'conversation' => $prompt->conversation,
            'max_tokens' => $maxTokens,
            'temperature' => $temperature,
            'site_id' => $siteId,
            'redaction' => $prompt->redactionDigest(),
        ];
        $responseSchema = $this->responseSchema($params);
        if ($responseSchema !== null) {
            $requestIdentity['response_schema'] = $this->schemaDigest($responseSchema);
        }

        $cacheKey = ($params['keep_answer'] ?? true) === false ? null : $this->generationCache?->keyForRequest($requestIdentity);

        $askId = $this->scalarString($params['ask_id'] ?? null);

        if ($cacheKey !== null) {
            $cached = $this->generationCache->get($cacheKey);
            $cachedResponse = $askId === '' || (is_array($cached) && ($cached['ask_id'] ?? null) === $askId)
                ? AiResponse::fromCacheArray($cached)
                : null;

            if ($cachedResponse instanceof AiResponse) {
                return new AiResponse(
                    content: $prompt->restore($cachedResponse->content),
                    tokensUsed: 0,
                    model: $cachedResponse->model,
                    duration: 0.0,
                    metadata: [
                        ...$cachedResponse->metadata,
                        'cache_hit' => true,
                    ],
                );
            }
        }

        $userId = $this->providerCallUserId($params) ?? Auth::id();
        $idempotencySource = $this->scalarString($params['idempotency_key'] ?? $cacheKey ?? json_encode($requestIdentity)) . ($askId === '' ? '' : '|' . $askId);
        $idempotencyKey = hash('sha256', $idempotencySource);
        $startTime = microtime(true);
        $mostAttempts = min($this->maxRetries, $this->positiveIntOrNull($params['max_attempts'] ?? null) ?? $this->maxRetries);

        for ($attempt = 1; ; $attempt++) {
            AssertProviderCallAllowedAction::run($model, $userId);
            if ($attempt === 1) {
                throw_if($this->isCircuitOpen($model), OpenAICircuitBreakerOpenException::class);
            }

            $refusal = null;

            try {
                $response = $this->sendPrism($providerName, $model, $prompt, $longestAnswer, $temperature, $idempotencyKey, $responseSchema, true, $refusal);

                break;
            } catch (Throwable $e) {
                if ($this->isCutOff($e)) {
                    $this->recordUsage(self::CUT_OFF_USAGE_ACTION, $model, $this->estimatedPromptTokens($prompt, $responseSchema), $longestAnswer, $params, $this->cutOffDetails());

                    throw new AiProviderOutputTruncatedException($model, $e);
                }

                if ($this->isChargedWithoutAnswer($e)) {
                    // Nobody says how long the lost answer was, so it counts as the longest one.
                    $this->recordUsage(self::LOST_USAGE_ACTION, $model, $this->estimatedPromptTokens($prompt, $responseSchema), $longestAnswer, $params, ['failed' => true]);
                }

                $failure = $this->explained($e, $model, $prompt->text(), $refusal);

                if (($failure instanceof AiServiceRefusedException && $failure->problem->isLasting()) || ! $this->isRetryable($e)) {
                    throw $failure;
                }

                $this->recordFailure($model);

                Log::warning('AI API attempt failed', [
                    'attempt' => $attempt,
                    'max_retries' => $mostAttempts,
                ]);

                if ($attempt >= $mostAttempts) {
                    throw $failure;
                }

                $delay = $this->retryDelay * (2 ** ($attempt - 1));
                $jitter = random_int(0, (int) ($delay * 0.1));
                Sleep::usleep(($delay + $jitter) * 1000);
            }
        }

        if ($response->finishReason === FinishReason::Length) {
            // Half a text would take the place of a whole page, so it is no answer either. The provider charges for it, and
            // nobody gets a response to record it from.
            $usage = $this->usageFromResponse($response);
            $this->recordUsage(self::CUT_OFF_USAGE_ACTION, $model, $this->promptTokens($usage), $this->completionTokens($usage), $params, $this->cutOffDetails());

            // Not retryable: a second request would be cut off at the same limit.
            throw new AiProviderOutputTruncatedException($model);
        }

        $duration = microtime(true) - $startTime;
        $this->resetCircuitBreaker($model);
        $usage = $this->usageFromResponse($response);
        $promptTokens = $this->promptTokens($usage);
        $completionTokens = $this->completionTokens($usage);
        $totalTokens = $promptTokens + $completionTokens;

        Log::debug('AI API Call Metrics', [
            'provider' => $providerName,
            'model' => $model,
            'total_tokens' => $totalTokens,
            'duration_ms' => round($duration * 1000, 2),
        ]);

        $aiResponse = new AiResponse(
            content: $response->text,
            tokensUsed: $totalTokens,
            model: $model,
            duration: $duration,
            metadata: [
                'prompt_tokens' => $promptTokens,
                'completion_tokens' => $completionTokens,
                'cache_hit' => false,
                'idempotency_key' => $idempotencyKey,
                'site_id' => $siteId,
            ],
        );

        if ($cacheKey !== null && $this->isComplete($response, $responseSchema)) {
            // The cache holds the raw provider text, never originals restored into it.
            $this->generationCache->put($cacheKey, [...$aiResponse->toCacheArray(), 'ask_id' => $askId]);
        }

        return new AiResponse($prompt->restore($aiResponse->content), $aiResponse->tokensUsed, $aiResponse->model, $aiResponse->duration, $aiResponse->metadata);
    }

    /**
     * @param  array<array-key, mixed>  $params
     * @return array<string, mixed>|null
     */
    private function responseSchema(array $params): ?array
    {
        $schema = $params['response_schema'] ?? null;

        if (! is_array($schema) || $schema === []) {
            return null;
        }

        $normalised = [];
        foreach ($schema as $key => $value) {
            $normalised[(string) $key] = $value;
        }

        return $normalised;
    }

    /**
     * Whether an answer may be given to the next person who asks the same: the provider finished it by itself,
     * and it has the shape that was asked for.
     *
     * @param  array<string, mixed>|null  $schema
     */
    private function isComplete(PrismTextResponse|PrismStructuredResponse $response, ?array $schema): bool
    {
        if ($response->finishReason !== FinishReason::Stop || trim($response->text) === '') {
            return false;
        }

        if ($schema === null) {
            return true;
        }

        try {
            $rules = json_decode(json_encode($schema, JSON_THROW_ON_ERROR), flags: JSON_THROW_ON_ERROR);

            return is_object($rules) && new CompliantValidator()->validate(json_decode($response->text, flags: JSON_THROW_ON_ERROR), $rules)->isValid();
        } catch (JsonException|SchemaException) {
            // Broken JSON, or a schema that cannot be checked: asking again is the safe side.
            return false;
        }
    }

    /** @param array<string, mixed> $schema */
    private function schemaDigest(array $schema): string
    {
        return hash('sha256', json_encode($schema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
    }

    /**
     * One request to Prism, as plain text or, when a JSON Schema is given, as a structured request
     * so the provider is asked for the schema's shape rather than prose we then parse.
     *
     * @param  array<string, mixed>|null  $responseSchema
     * @param  bool  $hasRoomToThink  Whether the length limit leaves room for thinking. Without it, a model that can answer at once is told to.
     * @param  RequestException|null  $refusal  What the service answered when it refused. Prism leaves it out of some exceptions.
     */
    private function sendPrism(
        string $providerName,
        string $model,
        OutboundPrompt $prompt,
        int $maxTokens,
        float $temperature,
        string $idempotencyKey,
        ?array $responseSchema,
        bool $hasRoomToThink = true,
        ?RequestException &$refusal = null,
    ): PrismTextResponse|PrismStructuredResponse {
        $provider = $this->resolveProvider($providerName);
        $system = $prompt->systemToSend();
        // Prism sends Google the schema in a field that Google's page no longer names (read on 29 December 2026), so it is told in words.
        $describesSchema = $responseSchema !== null
            && ($provider === Provider::Gemini || ($provider === Provider::Anthropic && ! ClaudeSchema::isSupported($responseSchema)));

        if ($describesSchema) {
            $system = ltrim($system . "\n\nAnswer with JSON only, without a code block and without any words around it. It has to match this JSON Schema:\n" . json_encode($responseSchema, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }

        $request = $responseSchema === null || $describesSchema
            ? Prism::text()
            : Prism::structured()->withSchema(new RawSchema('capell_response', $responseSchema));

        $request
            ->using($provider, $model, $this->providerConfigFor($providerName))
            ->withSystemPrompt($system)
            ->withMaxTokens($maxTokens)
            ->withClientOptions([
                'timeout' => max(1, $this->intConfig('timeout_seconds', 30)),
                'connect_timeout' => max(1, $this->intConfig('connect_timeout_seconds', 5)),
                'headers' => ['Idempotency-Key' => $idempotencyKey],
            ])
            // One try, so nothing is sent twice: the callback is only told what the service answered.
            ->withClientRetry(1, 0, static function (Throwable $exception) use (&$refusal): bool {
                $refusal = $exception instanceof RequestException ? $exception : null;

                return false;
            });

        $prompt->conversation === [] ? $request->withPrompt($prompt->user) : $request->withMessages($prompt->prismMessages());

        if (AiModels::takesTemperature($providerName, $model)) {
            $request->usingTemperature($temperature);
        }

        if (! $hasRoomToThink && AiModels::canAnswerAtOnce($providerName, $model)) {
            $request->withProviderOptions(['reasoning' => ['effort' => 'none']]);
        }

        if ($request instanceof StructuredPendingRequest) {
            return $this->withItsText($request->asStructured());
        }

        $response = $request->asText();

        return $describesSchema ? $this->withoutCodeBlock($response) : $response;
    }

    /** Prism gives Claude's structured answer back without its text, which is the only place the callers read. */
    private function withItsText(PrismStructuredResponse $response): PrismStructuredResponse
    {
        if ($response->text !== '') {
            return $response;
        }

        $blocks = is_array($response->raw['content'] ?? null) ? $response->raw['content'] : [];
        $text = implode('', array_map(
            static fn (mixed $block): string => is_array($block) && ($block['type'] ?? null) === 'text' && is_string($block['text'] ?? null) ? $block['text'] : '',
            $blocks,
        ));

        if ($text === '' && ($response->structured ?? []) !== []) {
            $text = json_encode($response->structured, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }

        return new PrismStructuredResponse($response->steps, $text, $response->structured, $response->finishReason, $response->usage, $response->meta, $response->toolCalls, $response->providerToolCalls, $response->toolResults, $response->additionalContent, $response->raw);
    }

    private function withoutCodeBlock(PrismTextResponse $response): PrismTextResponse
    {
        if (preg_match('/^```(?:json)?\s*(.*?)\s*```$/s', trim($response->text), $matches) !== 1) {
            return $response;
        }

        return new PrismTextResponse($response->steps, $matches[1], $response->finishReason, $response->toolCalls, $response->toolResults, $response->usage, $response->meta, $response->messages, $response->additionalContent, $response->raw);
    }

    private function currentFailures(?string $model = null): int
    {
        $state = Cache::get($this->circuitBreakerKey($model), ['failures' => 0]);
        $failures = is_array($state) ? ($state['failures'] ?? 0) : 0;

        return is_numeric($failures) ? (int) $failures : 0;
    }

    private function intConfig(string $key, int $default): int
    {
        $value = $this->config[$key] ?? $default;

        return is_numeric($value) ? (int) $value : $default;
    }

    private function intFrom(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function floatFrom(mixed $value): float
    {
        return is_numeric($value) ? (float) $value : 0.0;
    }

    private function scalarString(mixed $value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private function positiveIntOrNull(mixed $value): ?int
    {
        return is_numeric($value) && (int) $value > 0 ? (int) $value : null;
    }

    /** @param array<array-key, mixed> $params */
    private function providerCallUserId(array $params): int|string|null
    {
        $userId = $params['user_id'] ?? null;

        return is_int($userId) || (is_string($userId) && trim($userId) !== '') ? $userId : null;
    }

    private function assertModelAllowed(string $model): void
    {
        $allowed = $this->config['allowed_models'] ?? [];

        if (is_array($allowed) && $allowed !== [] && ! in_array($model, $allowed, true)) {
            throw new LogicException('The model "' . $model . '" is not on the allowed model list.');
        }
    }

    /**
     * The request exactly as it leaves this application: personal data masked, and refused when it is too long.
     * The masking happens here, the one place every provider call passes through.
     *
     * @param  array<array-key, mixed>  $params
     */
    private function outboundPrompt(array $params): OutboundPrompt
    {
        $prompt = OutboundPrompt::fromMessages($params['messages'] ?? []);

        if ($this->shouldRedact($params)) {
            $prompt = $prompt->redactedBy($this->redactor ?? new RegexPromptRedactor);
        }

        $limit = max(1, $this->intConfig('max_prompt_chars', 60_000));
        $length = $prompt->length();

        if ($length > $limit) {
            throw new AiPromptTooLongException($length, $limit);
        }

        return $prompt;
    }

    /** @param array<array-key, mixed> $params */
    private function shouldRedact(array $params): bool
    {
        if (($this->config['redact_personal_data'] ?? true) !== true) {
            return false;
        }

        $siteId = $this->positiveIntOrNull($params['site_id'] ?? null);
        $disabledSites = $this->config['redaction_disabled_site_ids'] ?? [];

        return ! ($siteId !== null && is_array($disabledSites) && in_array($siteId, array_map(static fn (mixed $id): int => is_numeric($id) ? (int) $id : 0, $disabledSites), true));
    }

    private function usageFromResponse(mixed $response): mixed
    {
        if (! is_object($response) || ! isset($response->usage)) {
            return null;
        }

        return $response->usage;
    }

    private function promptTokens(mixed $usage): int
    {
        return is_object($usage) && isset($usage->promptTokens)
            ? (int) $usage->promptTokens
            : 0;
    }

    private function completionTokens(mixed $usage): int
    {
        if (! is_object($usage)) {
            return 0;
        }

        // Google charges for thinking as for the answer, and is the only one to count it apart.
        $thoughts = $this->resolveProvider($this->scalarString($this->config['provider'] ?? 'openai')) === Provider::Gemini ? ($usage->thoughtTokens ?? 0) : 0;

        return (int) ($usage->completionTokens ?? 0) + (int) $thoughts;
    }

    private function prismRunIdentity(mixed $response): string
    {
        if (is_object($response) && isset($response->meta) && is_object($response->meta) && isset($response->meta->id) && is_scalar($response->meta->id)) {
            return (string) $response->meta->id;
        }

        throw new AiContractRefusedException(ContractRefusal::InvalidUsage, 'Prism did not return a run identity.');
    }
}
