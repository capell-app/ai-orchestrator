<?php

declare(strict_types=1);

namespace Capell\MediaAI\Support;

use Capell\Core\Exceptions\OutboundRequestRefusedException;
use Capell\Core\Support\Http\OutboundHttp;
use Capell\Core\Support\Http\OutboundHttpPolicy;
use Capell\MediaAI\Contracts\ImageEditingProvider;
use Capell\MediaAI\Data\ImageDoctorResult;
use Capell\MediaAI\Data\ImageEditingRequestData;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * First-party HTTP image editing provider. The endpoint and key come from
 * configuration only; the endpoint must be HTTPS on an allow-listed host, redirects
 * are never followed, and request and response sizes are capped.
 */
final readonly class HttpImageEditingProvider implements ImageEditingProvider
{
    /**
     * @param  list<string>  $allowedHosts
     */
    public function __construct(
        private ?string $endpoint,
        private ?string $apiKey,
        private array $allowedHosts,
        private int $connectTimeoutSeconds = 5,
        private int $timeoutSeconds = 60,
        private int $maxRequestBytes = 10_485_760,
        private int $maxResponseBytes = 20_971_520,
    ) {}

    public function available(): bool
    {
        if ($this->endpoint === null || $this->apiKey === null || trim($this->apiKey) === '') {
            return false;
        }

        $parts = parse_url($this->endpoint);

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https' || isset($parts['user']) || isset($parts['pass'])) {
            return false;
        }

        $host = strtolower((string) ($parts['host'] ?? ''));

        return $host !== '' && in_array($host, array_map(strtolower(...), $this->allowedHosts), true);
    }

    public function edit(ImageEditingRequestData $request): ImageDoctorResult
    {
        if (! $this->available()) {
            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.not_configured'));
        }

        if (strlen($request->imageContents) > max(1, $this->maxRequestBytes)) {
            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.source_too_large'));
        }

        try {
            // The guarded client pins a public address, refuses redirects (so the bearer key
            // never reaches another host) and aborts oversized responses.
            $port = parse_url((string) $this->endpoint, PHP_URL_PORT);
            $pending = OutboundHttp::guarded(new OutboundHttpPolicy(
                schemes: ['https'],
                ports: [is_int($port) ? $port : 443],
                maxBytes: max(1, $this->maxResponseBytes),
                connectTimeoutSeconds: max(1, $this->connectTimeoutSeconds),
                timeoutSeconds: max(1, $this->timeoutSeconds),
            ))
                ->acceptJson()
                ->withToken((string) $this->apiKey);

            if ($request->request->executionId !== null) {
                $pending = $pending->withHeaders(['Idempotency-Key' => $request->request->executionId]);
            }

            $response = $pending->post((string) $this->endpoint, $request->toProviderPayload());
        } catch (Throwable $throwable) {
            // The guard refuses most destinations before sending; a size refusal comes after the
            // provider received the request. Either way a retry would only be refused again.
            $refused = $throwable instanceof OutboundRequestRefusedException;
            $neverSent = ($refused && $throwable->reason !== OutboundRequestRefusedException::REASON_SIZE)
                || ($throwable instanceof ConnectionException && $this->failedBeforeSending($throwable));

            Log::warning('capell-media-ai: image editing provider request failed.', [
                'exception' => $throwable::class,
                'operation' => $request->request->operation,
                'request_sent' => ! $neverSent,
            ]);

            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.provider_failed'), retryable: $neverSent && ! $refused);
        }

        // From here the provider received the request and may have charged for it, so
        // nothing below is retried.
        if (! $response->successful()) {
            Log::warning('capell-media-ai: image editing provider refused the request.', [
                'status' => $response->status(),
                'operation' => $request->request->operation,
            ]);

            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.provider_failed'), retryable: false);
        }

        $body = $response->json();

        if (strlen($response->body()) > $this->maxResponseBytes || ! is_array($body) || array_is_list($body)) {
            return ImageDoctorResult::failure((string) __('capell-ai-orchestrator::media-ai.provider_invalid_response'), retryable: false);
        }

        return new ImageDoctorResult(
            successful: true,
            altText: $this->stringValue($body, 'alt_text'),
            caption: $this->stringValue($body, 'caption'),
            imageBase64: $this->stringValue($body, 'image_base64'),
            imageMimeType: $this->stringValue($body, 'image_mime_type'),
        );
    }

    /**
     * Only a failure to resolve, reach or open a connection to the host proves the
     * request never left; a timeout or reset after that may follow a paid call.
     */
    private function failedBeforeSending(ConnectionException $exception): bool
    {
        $message = $exception->getMessage();

        if (preg_match('/cURL error (\d+)/', $message, $matches) !== 1) {
            return false;
        }

        return match ((int) $matches[1]) {
            6, 7, 35 => true,
            28 => str_contains($message, 'Connection timed out') || str_contains($message, 'Resolving timed out'),
            default => false,
        };
    }

    /** @param array<array-key, mixed> $body */
    private function stringValue(array $body, string $key): ?string
    {
        $value = $body[$key] ?? null;

        return is_string($value) && $value !== '' ? $value : null;
    }
}
