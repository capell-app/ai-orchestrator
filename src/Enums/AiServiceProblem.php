<?php

declare(strict_types=1);

namespace Capell\AIOrchestrator\Enums;

use Illuminate\Support\Str;

/** Why an AI service did not take a request, as far as somebody can do something about it. */
enum AiServiceProblem: string
{
    case KeyRefused = 'key_refused';
    case ModelUnknown = 'model_unknown';
    case LimitUsedUp = 'limit_used_up';
    case NoCredit = 'no_credit';
    case Busy = 'busy';
    /** The service gave its own reason, which only the server log may repeat. */
    case Other = 'other';

    /** @param  mixed  $answer  The body as read from JSON, when it was JSON. */
    public static function fromAnswer(int $status, mixed $answer, string $body): ?self
    {
        // The services name the reason in different places, and Ollama gives a sentence and nothing else.
        $reasons = array_filter([
            data_get($answer, 'error.code'),
            data_get($answer, 'error.type'),
            data_get($answer, 'error.details.error_code'),
        ], is_string(...));
        $words = Str::lower($body);

        return match (true) {
            $status === 402,
            in_array('credit_balance_exhausted', $reasons, true),
            Str::contains($words, ['credit balance', 'enable billing']) => self::NoCredit,
            Str::contains(implode(' ', $reasons), ['spend_limit', 'usage_limit', 'quota_exceeded']),
            Str::contains($words, ['api usage limits', 'perday']) => self::LimitUsedUp,
            // OpenAI's older, broader answer: "check your plan and billing details".
            in_array('insufficient_quota', $reasons, true) => self::NoCredit,
            $status === 404,
            in_array('model_not_found', $reasons, true) => self::ModelUnknown,
            in_array($status, [401, 403], true),
            $status === 400 && Str::contains($words, ['api key not valid', 'api_key_invalid']) => self::KeyRefused,
            in_array($status, [429, 503, 529], true) => self::Busy,
            default => null,
        };
    }

    /** Whether the same request will be refused again until somebody changes something. */
    public function isLasting(): bool
    {
        return ! in_array($this, [self::Busy, self::Other], true);
    }
}
